(function ($) {
    'use strict';
    var selector = 'form[data-asset-management-form]';
    var feedbackId = 0;

    function clearErrors(form) {
        form.find('[data-asset-inline-error], .invalid-feedback').remove();
        form.find('.is-invalid').removeClass('is-invalid').removeAttr('aria-invalid');
        form.find('[aria-describedby]').each(function () {
            var ids = this.getAttribute('aria-describedby').split(' ').filter(function (id) { return id.indexOf('asset-feedback-') !== 0; });
            if (ids.length) { this.setAttribute('aria-describedby', ids.join(' ')); } else { this.removeAttribute('aria-describedby'); }
        });
        form.find('[data-asset-errors], #asset-type-errors').prop('hidden', true).find('ul').empty();
    }

    function errors(form, fields) {
        clearErrors(form);
        var summary = form.find('#asset-type-errors, [data-asset-errors]').first();
        if (!summary.length) {
            summary = $('<div>', {'class':'col-12 alert alert-danger', role:'alert', tabindex:-1, 'data-asset-errors':''})
                .append($('<p>', {'class':'fw-semibold mb-1', text:'Review the submitted changes'})).append($('<ul>', {'class':'mb-0'})).prependTo(form);
        }
        Object.keys(fields).forEach(function (name) {
            var message = String(fields[name]);
            var field = form.find('[name]').filter(function () { return this.name === name || this.name === name + '[]'; }).first();
            var item = $('<li>');
            if (field.length && field.attr('type') !== 'hidden') {
                var id = field.attr('id') || 'asset-feedback-field-' + (++feedbackId);
                field.attr({id:id, 'aria-invalid':'true'}).addClass('is-invalid');
                var help = 'asset-feedback-' + (++feedbackId);
                $('<div>', {id:help, 'class':'invalid-feedback', 'data-asset-inline-error':'', text:message}).insertAfter(field);
                field.attr('aria-describedby', ((field.attr('aria-describedby') || '') + ' ' + help).trim());
                item.append($('<a>', {href:'#'+id, text:message}));
            } else { item.text(message); }
            summary.find('ul').append(item);
        });
        form.find('#asset-type-editor').prop('hidden', false);
        if (fields.reviewModels) { form.find('#asset-manufacturer-review').prop('hidden', false); }
        summary.prop('hidden', false).trigger('focus');
    }

    function editor() {
        var panel = $('#asset-type-editor');
        if (!panel.length) { return; }
        var form = panel.closest('form');
        var types = new Map(JSON.parse(panel.attr('data-types')).map(function (type) { return [type.code,type]; }));
        var target = String(form.find('[name=code]').val() || '');
        function open(code, reset, keepManual) {
            if (form.data('assetSubmitting')) { return; }
            if (panel.attr('data-state') === 'reviewing' && reset) {
                // Invalidate the server-owned preview before changing its editor target.
                form.data('assetNextEditor',code);
                form.find('input[name=action]').val('cancelModels');
                form.trigger('submit');
                return;
            }
            panel.prop('hidden', false);
            if (reset) {
                // Selections made for one editor target must not silently follow another.
                // A first target choice still retains an unbound discovery/prefix draft.
                if (target !== '' && target !== code) {
                    var hadManual = Boolean(String(form.find('[name=manualModels]').val() || '').trim());
                    var hadSelected = form.triggerHandler('asset:clearModels');
                    keepManual = false;
                    if (hadManual || hadSelected) {
                        $.notify('Device type changed', 'New model selections and manual identifiers were cleared. Select them again for this device type.', 'info');
                    }
                }
                target = code;
                var type = types.get(code) || {code:code, alias:'', description:'', associations:[], advanced:0};
                form.find('[name=code]').val(type.code).prop('readOnly',types.has(code));
                form.find('[name=alias]').val(type.alias);
                form.find('[name=description]').val(type.description);
                form.find('[name=expectedRamGiB]').val(type.expectedRamGiB || '');
                form.find('[name=expectedDiskGB]').val(type.expectedDiskGB || '');
                if (!keepManual) { form.find('[name=manualModels], [name=modelManufacturer]').val(''); }
                form.find('[name=reviewModels]').prop('checked',false);
                var associations = $('#asset-editor-associations').empty();
                type.associations.forEach(function (rule) {
                    var line = $('<div>', {'class':'border-bottom py-1 small'}).append($('<strong>').text(rule.identifier))
                        .append(document.createTextNode(' — '+(rule.mode.charAt(0).toUpperCase()+rule.mode.slice(1))+' ('+rule.manufacturer+') '));
                    $('<label>', {'class':'ms-2'}).append($('<input>', {'class':'form-check-input',type:'checkbox',name:'removeAssociations[]',value:rule.index}))
                        .append(document.createTextNode(' Remove association')).appendTo(line);
                    if (rule.mode==='exact') {
                        $('<label>', {'class':'ms-2'}).append($('<input>', {'class':'form-check-input',type:'checkbox',name:'convertAssociations[]',value:rule.index}))
                            .append(document.createTextNode(' Convert to prefix')).appendTo(line);
                    }
                    associations.append(line);
                });
                if (!type.associations.length) { associations.append($('<p>', {'class':'form-text mb-1',text:'No hardware model associations.'})); }
                $('#asset-editor-advanced').text(type.advanced ? type.advanced+' advanced rule(s) retained below.' : '');
                $('#asset-editor-type').val(types.has(code)?code:'');
                clearErrors(form);
                $('#asset-prefix-preview').prop('hidden',true);
            }
            form.triggerHandler('asset:selectionChanged');
        }
        $(document).off('click.assetEditor', '[data-asset-add], [data-asset-edit], [data-asset-open-editor], [data-asset-close-editor]')
            .on('click.assetEditor', '[data-asset-add], [data-asset-edit], [data-asset-open-editor], [data-asset-close-editor]', function (event) {
                event.preventDefault();
                if (form.data('assetSubmitting')) { return; }
                if ($(this).is('[data-asset-close-editor]')) { panel.prop('hidden',true); return; }
                if ($(this).is('[data-asset-add]')) { open('',true); }
                else if ($(this).is('[data-asset-edit]')) { open($(this).attr('data-asset-edit'),true); }
                else { open($('#asset-editor-type').val() || '',false); }
                panel[0].scrollIntoView({block:'nearest'});
                form.find('[name=code]').trigger('focus');
            });
        $('#asset-editor-type').off('change.assetEditor').on('change.assetEditor', function () { open(this.value,true,true); });
        form.find('[name=code]').off('change.assetEditor').on('change.assetEditor', function () {
            if (types.has(this.value)) { open(this.value,true,true); } else { target = this.value; }
        });
        form.attr('novalidate','novalidate');
    }

    function initialize() {
        $(selector).attr('novalidate','novalidate');
        editor();
    }

    // Native processForm supplies FormData, validation, disabling and notifyFromAPI.
    // The marker changes response format only; POST/list and every guard remain.
    $(document).off('submit.fogAssetManagement',selector).on('submit.fogAssetManagement',selector,function (event) {
        event.preventDefault();
        var form = $(this);
        if (form.data('assetSubmitting')) { return; }
        var submitter = event.originalEvent && event.originalEvent.submitter;
        if (submitter && $(submitter).attr('data-asset-model-action') === 'cancelModels') {
            form.find('input[name=action]').val('cancelModels');
        }
        if (!$.fn.processForm) {
            form.find('[name=_assetFeedback]').remove();
            form.triggerHandler('asset:collectModels');
            HTMLFormElement.prototype.submit.call(this);
            return;
        }
        clearErrors(form);
        var disabled = form.find(':disabled').toArray();
        form.triggerHandler('asset:collectModels');
        if (!form.find('[name=_assetFeedback]').length) { $('<input>', {type:'hidden',name:'_assetFeedback',value:'1'}).appendTo(form); }
        form.data('assetSubmitting',true);
        form.processForm(function (error,data) {
            var nextEditor = form.data('assetNextEditor');
            form.data('assetNextEditor',null);
            form.data('assetSubmitting',false);
            if (form.attr('id') === 'asset-type-form') {
                form.find('input[name=action]').val($('#asset-type-editor').attr('data-state') === 'reviewing' ? 'confirmModels' : 'saveModels');
            }
            $(disabled).prop('disabled',true);
            form.triggerHandler('asset:restoreModels');
            if (!document.documentElement.contains(form[0])) { return; }
            if (error === 'invalid') {
                var invalid = {};
                form.find('.is-invalid').each(function () { invalid[this.name || 'form'] = $(this).next('.invalid-feedback').text() || 'Review this field.'; });
                errors(form,invalid);
            } else if (error || !data || typeof data !== 'object' || data.error) {
                errors(form,(data && data.errors) || {form:(data && data.error) || 'Request failed. Check your session and reload if necessary; entered values have been kept.'});
            } else if (data.html) {
                var searchMode = $('#asset-search-mode').val(), typeFilter = $('#asset-type-filter').val();
                $('#asset-management-content table').each(function () {
                    if ($.fn.dataTable && $.fn.dataTable.isDataTable(this)) { $(this).DataTable().destroy(); }
                });
                $('#asset-management-content').replaceWith(data.html);
                if (searchMode !== undefined) { $('#asset-search-mode').val(searchMode); $('#asset-type-filter').val(typeFilter); }
                initialize();
                $(document).trigger('asset:contentUpdated');
                var panel = $('#asset-type-editor');
                if (nextEditor !== undefined && nextEditor !== null) {
                    if (nextEditor === '') { $('[data-asset-add]').trigger('click'); }
                    else { $('[data-asset-edit]').filter(function () { return $(this).attr('data-asset-edit') === nextEditor; }).trigger('click'); }
                } else if (panel.length && !panel.prop('hidden')) {
                    var focus = panel.attr('data-state') === 'reviewing' ? $('#asset-prefix-preview') : panel.find('[name=manualModels]');
                    if (panel.attr('data-state') === 'reviewing') { focus.attr('tabindex','-1'); }
                    focus.trigger('focus');
                    focus[0].scrollIntoView({block:'nearest'});
                }
            } else if (data.warning) { errors(form,{form:data.warning}); }
        }, form.attr('id') === 'asset-type-form' && form.find('input[name=action]').val() === 'cancelModels' ? ':input[type=hidden]' : ':input');
    });
    initialize();
})(jQuery);
