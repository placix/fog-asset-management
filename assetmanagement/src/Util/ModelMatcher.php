<?php

declare(strict_types=1);

namespace FOG\Plugins\AssetManagement\Util;

use InvalidArgumentException;

/**
 * Pure rule matcher. No FOG database access, state changes or manufacturer-specific code.
 */
final class ModelMatcher
{
    public const MODES = ['exact', 'prefix', 'suffix', 'contains'];
    private const SOURCES = ['sysproduct', 'sysversion', 'mbproductname'];

    /** @var array<string,string> normalized manufacturer alias => key */
    private $manufacturerAliases = [];

    /** @var array<string,array<string,string>> type code => metadata */
    private $types = [];

    /** @var array<int,array<string,string>> validated rules */
    private $rules = [];

    public function __construct(array $catalog)
    {
        if (($catalog['version'] ?? null) !== 1) {
            throw new InvalidArgumentException('Unsupported mapping catalog version.');
        }
        foreach (['manufacturers', 'types', 'rules'] as $section) {
            if (!isset($catalog[$section]) || !is_array($catalog[$section])) {
                throw new InvalidArgumentException('Missing/invalid catalog section: ' . $section);
            }
        }

        foreach ($catalog['manufacturers'] as $entry) {
            if (!is_array($entry) || !isset($entry['id'], $entry['names']) ||
                !is_string($entry['id']) || trim($entry['id']) === '' ||
                !is_array($entry['names']) || count($entry['names']) === 0) {
                throw new InvalidArgumentException('Invalid manufacturer definition.');
            }
            $id = $entry['id'];
            foreach ($entry['names'] as $name) {
                if (!is_string($name) || self::normalize($name) === '') {
                    throw new InvalidArgumentException('Invalid manufacturer alias.');
                }
                $key = self::normalize($name);
                if (isset($this->manufacturerAliases[$key]) && $this->manufacturerAliases[$key] !== $id) {
                    throw new InvalidArgumentException('Manufacturer alias belongs to multiple manufacturers: ' . $name);
                }
                $this->manufacturerAliases[$key] = $id;
            }
        }

        foreach ($catalog['types'] as $entry) {
            if (!is_array($entry) || !isset($entry['code'], $entry['alias']) ||
                !is_string($entry['code']) || trim($entry['code']) === '' ||
                !is_string($entry['alias']) || trim($entry['alias']) === '') {
                throw new InvalidArgumentException('Invalid internal type definition.');
            }
            if (isset($this->types[$entry['code']])) {
                throw new InvalidArgumentException('Duplicate internal type code.');
            }
            $this->types[$entry['code']] = ['code' => $entry['code'], 'alias' => $entry['alias']];
        }

        $knownManufacturerIDs = array_values(array_unique(array_values($this->manufacturerAliases)));
        foreach ($catalog['rules'] as $rule) {
            if (!is_array($rule)) {
                throw new InvalidArgumentException('Invalid rule.');
            }
            foreach (['manufacturer', 'source', 'mode', 'pattern', 'type'] as $name) {
                if (!isset($rule[$name]) || !is_string($rule[$name]) || trim($rule[$name]) === '') {
                    throw new InvalidArgumentException('Rule is missing a nonempty field: ' . $name);
                }
            }
            if (!in_array($rule['manufacturer'], $knownManufacturerIDs, true) ||
                !in_array($rule['source'], self::SOURCES, true) ||
                !in_array($rule['mode'], self::MODES, true) ||
                !isset($this->types[$rule['type']])) {
                throw new InvalidArgumentException('Rule references unknown value.');
            }
            $rule['pattern'] = self::normalize($rule['pattern']);
            if (strpos($rule['pattern'],'*') !== false || ($rule['mode'] !== 'exact' && preg_match_all('/./us',$rule['pattern']) < 4)) {
                throw new InvalidArgumentException('Wildcard rules require a bare literal of at least four characters; wildcard notation belongs in the editor.');
            }
            $this->rules[] = $rule;
        }
    }

    /**
     * @param array<string,mixed> $inventory FOS-style inventory keys, including sysman
     * @return array<string,mixed> status and classification details; never changes inventory
     */
    public function match(array $inventory): array
    {
        foreach (array_merge(['sysman'], self::SOURCES) as $field) {
            if (isset($inventory[$field]) && (!is_string($inventory[$field]) || !preg_match('//u', $inventory[$field]))) {
                return ['status' => 'unmatched', 'reason' => 'invalid_inventory'];
            }
        }
        $manufacturer = self::normalize((string) ($inventory['sysman'] ?? ''));
        if (!isset($this->manufacturerAliases[$manufacturer])) {
            return ['status' => 'unmatched', 'reason' => 'unknown_manufacturer'];
        }
        $manufacturerId = $this->manufacturerAliases[$manufacturer];
        $bestScore = -1;
        $winningTypes = [];
        $matchingRules = [];
        foreach ($this->rules as $rule) {
            if ($rule['manufacturer'] !== $manufacturerId) {
                continue;
            }
            $value = self::normalize((string) ($inventory[$rule['source']] ?? ''));
            if ($value === '') {
                continue;
            }
            $pattern = $rule['pattern'];
            $isMatch = self::matchesCanonical($value, $pattern, $rule['mode']);
            if (!$isMatch) {
                continue;
            }
            // Exact wins; all wildcard modes tie. Never choose between different target types.
            $score = $rule['mode'] === 'exact' ? 1 : 0;
            if ($score > $bestScore) {
                $bestScore = $score;
                $winningTypes = [];
                $matchingRules = [];
            }
            if ($score === $bestScore) {
                $winningTypes[$rule['type']] = true;
                $matchingRules[] = [
                    'manufacturer' => $rule['manufacturer'],
                    'source' => $rule['source'],
                    'mode' => $rule['mode'],
                    'pattern' => $rule['pattern'],
                    'type' => $rule['type'],
                ];
            }
        }
        if ($bestScore < 0) {
            return ['status' => 'unmatched', 'reason' => 'no_matching_rule'];
        }
        if (count($winningTypes) !== 1) {
            return ['status' => 'ambiguous', 'reason' => 'conflicting_rules', 'rules' => $matchingRules];
        }
        $code = (string) key($winningTypes);
        return [
            'status' => 'matched',
            'internal_type' => $code,
            'alias' => $this->types[$code]['alias'],
            'rules' => $matchingRules,
        ];
    }

    /** Literal matching over already normalized text; no regex/glob interpretation. */
    public static function matchesCanonical(string $value, string $pattern, string $mode): bool
    {
        if ($value === '' || $pattern === '') { return false; }
        switch ($mode) {
            case 'exact': return $value === $pattern;
            case 'prefix': return strpos($value,$pattern) === 0;
            case 'suffix': return strlen($value) >= strlen($pattern) && substr($value,-strlen($pattern)) === $pattern;
            case 'contains': return strpos($value,$pattern) !== false;
            default: throw new InvalidArgumentException('Unsupported model matching mode.');
        }
    }

    public static function notation(array $rule): string
    {
        return (in_array($rule['mode'],['suffix','contains'],true) ? '*' : '') . $rule['pattern']
            . (in_array($rule['mode'],['prefix','contains'],true) ? '*' : '');
    }

    private static function normalize(string $value): string
    {
        $collapsed = preg_replace('/\s+/u', ' ', trim($value));
        if ($collapsed === null) {
            throw new InvalidArgumentException('Invalid text encoding in model identifier.');
        }
        return strtoupper($collapsed);
    }
}
