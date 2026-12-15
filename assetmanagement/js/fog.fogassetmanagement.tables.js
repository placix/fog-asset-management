(function ($) {
    'use strict';
    function initialize() {
    if (!$.fn.registerTable) { return; }
    var assets = $('#asset-data-table');
    var buttons = {
        // Buttons 3.0.2 renders Bootstrap collection links without the item class.
        // Set the liner class on this instance so rebuilt menus keep native styling.
        dom: {collection: {button: {liner: {className: 'dropdown-item link-body-emphasis'}}}},
        buttons: [
            {extend: 'colvis', columns: ':not(.noVis)', text: 'Column Visibility'},
            {text: 'Refresh', action: function (e, dt) {
                if (dt.ajax.url()) { dt.ajax.reload(null, false); } else { dt.draw(false); }
            }}
        ]
    };
    if (assets.length && !$.fn.dataTable.isDataTable(assets[0])) {
        var initial = JSON.parse(assets.attr('data-request'));
        var columns = [];
        assets.find('thead th').each(function () {
            var key = $(this).attr('data-col');
            columns.push({data: key, name: key, orderable: ['alias', 'status', 'actions'].indexOf(key) < 0,
                searchable: key !== 'actions', responsivePriority: key === 'hostName' ? 1 : (key === 'actions' ? 2 : 10)});
        });
        var lastRequest = null;
        assets.on('processing.dt.asset', function (e, settings, busy) {
            $('#asset-preview-page').prop('disabled', busy || !lastRequest);
        });
        var grid = assets.registerTable(null, {
            serverSide: true, processing: true, scroller: false, select: false,
            columns: columns, order: [[0, 'asc']], orderMulti: false,
            lengthMenu: [10, 25, 50, 100], pageLength: 25,
            buttons: buttons, search: {search: initial.search.value}, searchDelay: 350,
            ajax: function (request, callback) {
                request.searchBy = $('#asset-search-mode').val();
                request.type = $('#asset-type-filter').val();
                lastRequest = null;
                $('#asset-preview-page').prop('disabled', true);
                $.ajax({url: '?node=fogassetmanagement&sub=list&table=assets', type: 'GET', dataType: 'json',
                    data: {parameters: JSON.stringify(request)}}).done(function (json) {
                    // DataTables ignores out-of-order responses; so must the preview/notice controls.
                    if (json.draw !== request.draw || request.draw !== grid.settings()[0].iDraw) { callback(json); return; }
                    lastRequest = JSON.stringify(request);
                    $('#asset-table-request').val(lastRequest);
                    $('#asset-lookup-message').text(json.notice || '');
                    callback(json);
                    $('#asset-preview-page').prop('disabled', false);
                }).fail(function (xhr) {
                    $.notifyFromAPI(xhr.responseJSON, xhr);
                    callback({draw: request.draw, recordsTotal: 0, recordsFiltered: 0, data: []});
                });
            }
        });
        $('#asset-search-mode, #asset-type-filter').on('change.asset', function () {
            grid.ajax.reload(); // DataTables resets the page, preserving its current search.
        });
    }
    var models = $('#asset-model-table');
    if (models.length && !$.fn.dataTable.isDataTable(models[0])) {
        var selected = new Map();
        function entry(input) {
            return {label:$(input).attr('data-model') + ' / ' + $(input).attr('data-manufacturer'), review:$(input).attr('data-review') === '1'};
        }
        models.find('input[name="models[]"]:checked').each(function () {
            selected.set(this.value, entry(this));
        });
        var selectionForm = models.closest('form')[0];
        function selectionChanged() {
            $('#asset-model-selection').text(selected.size + ' selected: ' + Array.from(selected.values()).map(function (value) { return value.label; }).join('; '));
            var form = $(selectionForm);
            var required = Boolean(String(form.find('[name=manualModels]').val() || '').trim())
                || Array.from(selected.values()).some(function (value) { return value.review; });
            form.find('#asset-manufacturer-review').prop('hidden',!required);
            form.find('[name=reviewModels]').prop('required',required);
        }
        var modelOptions = {serverSide: false, scroller: false, select: false, order: [], buttons: buttons,
            // Scroll the table itself so the native toolbar and footer stay in view.
            // Responsive details cannot own the original checkbox form state.
            responsive: false, scrollX: true, colReorder: false,
            columns: models.find('thead th').map(function (index) { return {data: index, name: 'model' + index}; }).get()};
        if (models.find('[data-model-select]').length) { modelOptions.columnDefs = [{targets: 0, orderable: false, searchable: false}]; }
        if (models.find('[data-prefix-action]').length) {
            modelOptions.columnDefs.push({targets: models.find('thead th').length - 1, orderable: false, searchable: false});
        }
        var modelGrid = models.registerTable(null, modelOptions);
        models.on('change.asset', 'input[name="models[]"]', function () {
            if (this.disabled) { return; }
            if (this.checked) { selected.set(this.value, entry(this)); } else { selected.delete(this.value); }
            selectionChanged();
        });
        models.on('draw.dt.asset', function () {
            models.find('input[name="models[]"]').each(function () { this.checked = selected.has(this.value); });
        });
        models.on('click.asset', '[data-asset-prefix-model]', function () {
            var form = $(this).closest('form');
            if (form.data('assetSubmitting') || $('#asset-type-editor').attr('data-state') === 'reviewing') { return; }
            var field = form.find('textarea[name="manualModels"]');
            var vendor = form.find('input[name="modelManufacturer"]');
            var name = $(this).attr('data-asset-prefix-manufacturer');
            var model = $(this).attr('data-asset-prefix-model');
            if (model.indexOf('*') >= 0) {
                $.notify('Review model identifier', 'This discovered identifier contains a literal wildcard. Enter a reviewed prefix manually.', 'warning');
                return;
            }
            if (field.val().trim() && vendor.val().trim() && vendor.val().trim().toUpperCase() !== name.trim().toUpperCase()) {
                $.notify('Review manufacturer', 'The entered identifiers use another manufacturer. Save or clear that input before preparing this prefix.', 'warning');
                return;
            }
            var lines = field.val().trim();
            field.val((lines ? lines + '\n' : '') + model + '*');
            vendor.val(name);
            form.find('#asset-type-editor').prop('hidden',false);
            $(this).closest('tr').find('input[name="models[]"]').prop('checked', false).trigger('change');
            selectionChanged();
            // No assumed prefix length. The operator chooses what to shorten before preview/confirmation.
            field[0].focus();
            var start = field.val().length - model.length - 1;
            field[0].setSelectionRange(start, start + model.length);
            field[0].scrollIntoView({block: 'center'});
        });
        if (selectionForm) {
            $(selectionForm).on('asset:collectModels', function () {
                $(selectionForm).find('input[data-asset-selected-model]').remove();
                // Only the full selected-token set enters FormData; detached/paged nodes do not duplicate it.
                $(modelGrid.rows().nodes()).find('input[name="models[]"]').attr('data-asset-model-checkbox','').removeAttr('name');
                selected.forEach(function (value, token) {
                    $('<input>', {type: 'hidden', name: 'models[]', value: token, 'data-asset-selected-model': ''}).appendTo(selectionForm);
                });
            }).on('asset:restoreModels', function () {
                $(selectionForm).find('input[data-asset-selected-model]').remove();
                $(modelGrid.rows().nodes()).find('input[data-asset-model-checkbox]').attr('name','models[]')
                    .prop('disabled',function () { return $('#asset-type-editor').attr('data-state') === 'reviewing' || $(this).attr('data-unavailable') === '1'; });
                $(modelGrid.rows().nodes()).find('[data-asset-prefix-model]').prop('disabled',$('#asset-type-editor').attr('data-state') === 'reviewing');
            }).on('asset:clearModels', function () {
                var hadSelected = selected.size > 0;
                selected.clear();
                $(modelGrid.rows().nodes()).find('input[data-unavailable]').prop('checked',false);
                $(selectionForm).find('input[data-asset-selected-model]').remove();
                selectionChanged();
                return hadSelected;
            }).on('asset:selectionChanged', selectionChanged)
                .on('input.assetReview change.assetReview','[name=manualModels]',selectionChanged);
            selectionChanged();
        }
    }
    var summary = $('#asset-import-table');
    if (summary.length && !$.fn.dataTable.isDataTable(summary[0]) && summary.find('tbody tr').length > 10) {
        summary.registerTable(null, {serverSide: false, scroller: false, select: false, order: [], buttons: buttons,
            columns: [{data: 0, name: 'status'}, {data: 1, name: 'definition'}, {data: 2, name: 'change'}]});
    }
    }
    $(document).off('asset:contentUpdated.assetTables').on('asset:contentUpdated.assetTables',initialize);
    initialize();
})(jQuery);
