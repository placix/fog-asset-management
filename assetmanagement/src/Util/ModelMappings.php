<?php
declare(strict_types=1);
namespace FOG\Plugins\AssetManagement\Util;

/** User-facing model associations translated into the existing, manufacturer-scoped catalog. */
final class ModelMappings
{
    private static function reliable(string $value): bool
    {
        return !in_array(Catalog::normalize($value), ['', 'UNKNOWN', 'NONE', 'N/A', 'NOT SPECIFIED',
            'DEFAULT STRING', 'SYSTEM MANUFACTURER', 'TO BE FILLED BY O.E.M.'], true);
    }

    private static function manufacturer(array $catalog, string $name): string
    {
        $found = [];
        foreach ($catalog['manufacturers'] as $entry) {
            foreach ($entry['names'] as $alias) {
                if (Catalog::normalize($alias) === Catalog::normalize($name)) { $found[$entry['id']] = true; }
            }
        }
        if (count($found) > 1) { throw new \InvalidArgumentException('Manufacturer spelling is ambiguous. Review Advanced settings.'); }
        return $found ? (string)key($found) : '';
    }

    public static function discover(array $groups, array $catalog): array
    {
        $matcher = new ModelMatcher($catalog);
        $models = $vendors = [];
        foreach ($groups as $group) {
            $manufacturer = (string)($group['manufacturer'] ?? '');
            $model = (string)($group['model'] ?? '');
            $valid = true;
            try {
                Catalog::text($manufacturer);
                Catalog::text($model);
            } catch (\InvalidArgumentException $error) { $valid = false; }
            $identity = [Catalog::normalize($manufacturer), Catalog::normalize($model)];
            $token = hash('sha256', json_encode($identity, JSON_THROW_ON_ERROR));
            $vendor = self::manufacturer($catalog, $manufacturer) ?: $identity[0];
            $vendors[$identity[1]][$vendor] = true;
            if (!isset($models[$token])) {
                $match = $matcher->match(['sysman' => $manufacturer, 'sysproduct' => $model]);
                $models[$token] = ['token' => $token, 'manufacturer' => $manufacturer, 'model' => $model,
                    'hostCount' => 0, 'type' => $match['internal_type'] ?? '', 'status' => $match['status'],
                    'rules' => $match['rules'] ?? [],
                    'available' => $valid && self::reliable($manufacturer) && self::reliable($model),
                    'review' => false];
            }
            $models[$token]['hostCount'] += (int)$group['hostCount'];
        }
        foreach ($models as &$model) {
            $model['review'] = count($vendors[Catalog::normalize($model['model'])]) > 1;
        }
        unset($model);
        uasort($models, static function ($a, $b) {
            return [!($a['status'] !== 'matched' || !$a['available'] || $a['review']), $a['model'], $a['manufacturer']]
                <=> [!($b['status'] !== 'matched' || !$b['available'] || $b['review']), $b['model'], $b['manufacturer']];
        });
        return $models;
    }

    public static function identifier(string $identifier): array
    {
        $identifier = Catalog::text($identifier, 256);
        $leading = $identifier[0] === '*';
        $trailing = substr($identifier,-1) === '*';
        $literal = substr($identifier,$leading ? 1 : 0,strlen($identifier)-($leading ? 1 : 0)-($trailing ? 1 : 0));
        if ($literal === '' || strpos($literal,'*') !== false || substr_count($identifier,'*') !== (int)$leading+(int)$trailing) {
            throw new \InvalidArgumentException('Use an exact identifier, prefix*, *suffix or *contains*; embedded or repeated wildcards are not supported.');
        }
        $mode = $leading ? ($trailing ? 'contains' : 'suffix') : ($trailing ? 'prefix' : 'exact');
        $pattern = Catalog::normalize(Catalog::text($literal));
        if ($mode !== 'exact' && preg_match_all('/./us',$pattern) < 4) {
            throw new \InvalidArgumentException('Wildcard identifiers require at least four characters in the literal portion.');
        }
        return ['mode'=>$mode, 'pattern'=>$pattern];
    }

    public static function needsPreview(array $manual, array $convert = []): bool
    {
        $wildcard = (bool)$convert;
        foreach ($manual as $identifier) { $wildcard = self::identifier($identifier)['mode'] !== 'exact' || $wildcard; }
        return $wildcard;
    }

    /** Explicit selected associations only; never infer prefix length or alter alternative sources. */
    public static function save(array $catalog, array $discovered, string $code, string $alias,
        array $selected, array $remove, array $manual, string $manualManufacturer, bool $review, array $convert = []): array
    {
        $code = Catalog::text($code, 64);
        $alias = Catalog::text($alias, 255, true);
        $typeIndex = null;
        foreach ($catalog['types'] as $index => $type) {
            if ($type['code'] === $code) { $typeIndex = $index; }
        }
        if ($alias === '' && $typeIndex !== null) { $alias = $catalog['types'][$typeIndex]['alias']; }
        if ($alias === '') { throw new \InvalidArgumentException('Enter a Model Alias when creating a new internal device type.'); }
        Catalog::text($alias);
        if ($typeIndex === null) {
            $catalog['types'][] = ['code' => $code, 'alias' => $alias, 'description' => ''];
        } else {
            $catalog['types'][$typeIndex]['alias'] = $alias;
        }
        $pairs = [];
        foreach ($convert as $index) {
            if (!is_string($index) || !preg_match('/^[0-9]+$/D', $index) || !isset($catalog['rules'][(int)$index])
                || in_array((int)$index, array_map('intval', $remove), true)) { throw new \InvalidArgumentException('Invalid association conversion.'); }
            $rule = $catalog['rules'][(int)$index];
            if ($rule['type'] !== $code || $rule['source'] !== 'sysproduct' || $rule['mode'] !== 'exact') {
                throw new \InvalidArgumentException('Only this type\'s exact hardware model can be converted.');
            }
            $name = '';
            foreach ($catalog['manufacturers'] as $vendor) { if ($vendor['id'] === $rule['manufacturer']) { $name = $vendor['names'][0]; } }
            $parsed = self::identifier($rule['pattern'] . '*');
            if (!self::reliable($name) || !self::reliable($parsed['pattern'])) {
                throw new \InvalidArgumentException('Review missing or unsupported manufacturer/model information under Advanced.');
            }
            $pairs[] = [$name, $parsed['pattern'], 'prefix'];
        }
        foreach ($remove as $index) {
            if (!is_string($index) || !preg_match('/^[0-9]+$/D', $index) || !isset($catalog['rules'][(int)$index])) {
                throw new \InvalidArgumentException('Invalid model association. Reload the page.');
            }
            $rule = $catalog['rules'][(int)$index];
            if ($rule['type'] !== $code || $rule['source'] !== 'sysproduct') {
                throw new \InvalidArgumentException('Only this type\'s hardware model associations can be removed here.');
            }
        }
        $removing = array_map('intval', array_merge($remove, $convert));
        $catalog['rules'] = array_values(array_filter($catalog['rules'], static function ($rule, $index) use ($removing) {
            return !in_array($index, $removing, true);
        }, ARRAY_FILTER_USE_BOTH));
        foreach (array_unique($selected, SORT_REGULAR) as $token) {
            if (!is_string($token) || !isset($discovered[$token]) || !$discovered[$token]['available']) {
                throw new \InvalidArgumentException('Hardware model unavailable or manufacturer unknown. Refresh discovery or review Advanced settings.');
            }
            $entry = $discovered[$token];
            if ($entry['review'] && !$review) {
                throw new \InvalidArgumentException('This model identifier occurs under multiple manufacturers. Review the selected manufacturer/model pairs and confirm.');
            }
            $pairs[] = [$entry['manufacturer'], $entry['model'], 'exact'];
        }
        $context = [];
        foreach ($pairs as $pair) { $context[Catalog::normalize($pair[0])] = $pair[0]; }
        foreach ($catalog['rules'] as $rule) {
            if ($rule['type'] !== $code) { continue; }
            foreach ($catalog['manufacturers'] as $vendor) {
                if ($vendor['id'] === $rule['manufacturer']) {
                    $context[$vendor['id']] = $vendor['names'][0];
                }
            }
        }
        // Resolve canonical aliases before deciding whether a manual model has one safe context.
        $contexts = [];
        foreach ($context as $name) { $contexts[self::manufacturer($catalog, $name) ?: Catalog::normalize($name)] = $name; }
        foreach ($manual as $model) {
            $parsed = self::identifier($model);
            $model = $parsed['pattern'];
            $manufacturer = $manualManufacturer;
            if ($manufacturer === '' && count($contexts) === 1) { $manufacturer = (string)reset($contexts); }
            if (!self::reliable($manufacturer) || !self::reliable($model)) {
                throw new \InvalidArgumentException('Choose a reliable manufacturer for manually entered models; no manufacturer is inferred across conflicting contexts.');
            }
            Catalog::text($manufacturer);
            // A name may be entered explicitly for unseen hardware, but this requires review.
            if (!$review) { throw new \InvalidArgumentException('Review and confirm the manufacturer for manually entered model identifiers.'); }
            $pairs[] = [$manufacturer, $model, $parsed['mode']];
        }
        foreach ($pairs as [$manufacturer, $model, $mode]) {
            $vendor = self::manufacturer($catalog, $manufacturer);
            if ($vendor === '') {
                $vendor = 'model-' . substr(hash('sha256', Catalog::normalize($manufacturer)), 0, 40);
                foreach ($catalog['manufacturers'] as $existing) {
                    if ($existing['id'] === $vendor) { throw new \InvalidArgumentException('Manufacturer identity conflict; review Advanced settings.'); }
                }
                $catalog['manufacturers'][] = ['id' => $vendor, 'names' => [$manufacturer]];
            }
            $exists = false;
            foreach ($catalog['rules'] as $rule) {
                if ($rule['manufacturer'] === $vendor && $rule['source'] === 'sysproduct'
                    && $rule['mode'] === $mode && Catalog::normalize($rule['pattern']) === Catalog::normalize($model)) {
                    if ($rule['type'] !== $code) {
                        throw new \InvalidArgumentException('Hardware model already belongs to another type. Remove that association first; existing host types remain protected.');
                    }
                    $exists = true;
                }
            }
            if (!$exists) {
                $catalog['rules'][] = ['manufacturer' => $vendor, 'source' => 'sysproduct', 'mode' => $mode, 'pattern' => $model, 'type' => $code];
            }
        }
        Catalog::validate($catalog);
        return $catalog;
    }

    /** The same matcher and validated candidate used by commit, with scope-limited discovery counts. */
    public static function plan(array $before, array $discovered, string $code, string $alias,
        array $selected, array $remove, array $manual, string $manufacturer, bool $review, array $convert = []): array
    {
        $candidate = self::save($before, $discovered, $code, $alias, $selected, $remove, $manual, $manufacturer, $review, $convert);
        $wildcards = $added = [];
        foreach ($candidate['rules'] as $rule) {
            if ($rule['type'] !== $code || $rule['source'] !== 'sysproduct' || $rule['mode'] === 'exact') { continue; }
            $wildcards[] = $rule;
            $exists = false;
            foreach ($before['rules'] as $old) {
                if ($rule['manufacturer'] === $old['manufacturer'] && $old['source'] === 'sysproduct' && $old['mode'] === $rule['mode']
                    && $old['type'] === $code && Catalog::normalize($old['pattern']) === Catalog::normalize($rule['pattern'])) { $exists = true; }
            }
            if (!$exists) { $added[] = $rule; }
        }
        $conflicts = [];
        foreach ($added as $wildcard) {
            foreach ($candidate['rules'] as $other) {
                if ($other['manufacturer'] === $wildcard['manufacturer'] && $other['source'] === 'sysproduct'
                    && $other['mode'] === 'exact' && $other['type'] !== $code
                    && ModelMatcher::matchesCanonical(Catalog::normalize($other['pattern']),Catalog::normalize($wildcard['pattern']),$wildcard['mode'])) {
                    $conflicts[] = ['pattern'=>$other['pattern'], 'type'=>$other['type']];
                }
            }
        }
        $oldMatcher = new ModelMatcher($before); $newMatcher = new ModelMatcher($candidate);
        $rows = []; $probes = [];
        foreach ($wildcards as $wildcard) {
            $probe = $candidate; $probe['rules'] = [$wildcard];
            $probes[] = [$wildcard, new ModelMatcher($probe), in_array($wildcard, $added, true)];
        }
        foreach ($discovered as $entry) {
            $inventory = ['sysman'=>$entry['manufacturer'], 'sysproduct'=>$entry['model']];
            $old = $oldMatcher->match($inventory); $new = $newMatcher->match($inventory);
            $notation = []; $inManufacturer = false; $isNew = false;
            foreach ($probes as [$wildcard, $probe, $addedWildcard]) {
                if (!ModelMatcher::matchesCanonical(Catalog::normalize($entry['model']),Catalog::normalize($wildcard['pattern']),$wildcard['mode'])) { continue; }
                $notation[] = ModelMatcher::notation($wildcard);
                // Ask the matcher rather than duplicating manufacturer alias/wildcard semantics.
                if ($probe->match($inventory)['status'] === 'matched') {
                    $inManufacturer = true;
                    if ($addedWildcard) { $isNew = true; }
                }
            }
            if (!$notation) { continue; }
            $status = !$entry['available'] ? 'Unknown or incomplete manufacturer/model; review required'
                : (!$inManufacturer ? 'Different manufacturer; not matched'
                    : ($new['status'] === 'ambiguous' || ($new['internal_type'] ?? '') !== $code
                        ? 'Conflicting assignment' : (($old['internal_type'] ?? '') === $code ? 'Existing compatible mapping' : 'Matching hardware model')));
            if ($inManufacturer && $isNew && ($new['status'] === 'ambiguous'
                || ($old['status'] === 'matched' && $old['internal_type'] !== $code))) {
                $status = 'Conflicting assignment';
                $conflicts[] = ['pattern'=>$entry['model'], 'type'=>$old['internal_type'] ?? 'ambiguous'];
            }
            $rows[] = ['manufacturer'=>$entry['manufacturer'], 'model'=>$entry['model'], 'hostCount'=>$entry['hostCount'],
                'rules'=>array_values(array_unique($notation)), 'before'=>$old['internal_type'] ?? $old['status'],
                'after'=>$new['internal_type'] ?? $new['status'], 'status'=>$status];
        }
        $changes = [];
        foreach ($candidate['rules'] as $rule) { if (!in_array($rule, $before['rules'], true)) { $changes[] = ['action'=>'Add', 'rule'=>$rule]; } }
        foreach ($before['rules'] as $rule) { if (!in_array($rule, $candidate['rules'], true)) { $changes[] = ['action'=>'Remove', 'rule'=>$rule]; } }
        return ['catalog'=>$candidate, 'rows'=>$rows, 'wildcards'=>$wildcards, 'changes'=>$changes, 'conflicts'=>$conflicts, 'blocked'=>(bool)$conflicts];
    }

    public static function digest(array $plan): string { return hash('sha256', json_encode($plan, JSON_THROW_ON_ERROR)); }
}
