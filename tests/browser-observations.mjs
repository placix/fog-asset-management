export function readColumnMenu(buttonSelector) {
    const button = document.querySelector(buttonSelector);
    const menu = document.querySelector('.dt-button-collection');
    const describe = element => element && ({
        tag: element.localName, id: element.id, classes: Array.from(element.classList)
    });
    const describeBox = element => {
        if (!element) return null;
        const {left, top, right, bottom, width, height} = element.getBoundingClientRect();
        const css = getComputedStyle(element);
        return {
            element: describe(element), rect: {left, top, right, bottom, width, height},
            scroll: {x: element.scrollLeft, y: element.scrollTop}, offsetParent: describe(element.offsetParent),
            style: {
                display: css.display, visibility: css.visibility, opacity: css.opacity,
                position: css.position, zIndex: css.zIndex, overflowX: css.overflowX,
                overflowY: css.overflowY, scrollBehavior: css.scrollBehavior, paddingInlineStart: css.paddingInlineStart,
                textDecorationLine: css.textDecorationLine, color: css.color, backgroundColor: css.backgroundColor,
                fontFamily: css.fontFamily, fontSize: css.fontSize, pointerEvents: css.pointerEvents,
                clipPath: css.clipPath
            }
        };
    };
    const pointer = element => {
        const {left, top, width, height} = element.getBoundingClientRect();
        const x = left + width / 2;
        const y = top + height / 2;
        const hit = document.elementFromPoint(x, y);
        return {
            x, y, reaches: element.contains(hit), target: describeBox(hit),
            layers: document.elementsFromPoint(x, y).slice(0, 6).map(describeBox)
        };
    };
    const ancestry = [];
    for (let parent = menu?.parentElement; parent; parent = parent.parentElement) {
        ancestry.push(describeBox(parent));
    }
    const items = [...(menu?.querySelectorAll('.buttons-columnVisibility > a') ?? [])];
    return {
        viewport: {width: innerWidth, height: innerHeight, zoom: visualViewport?.scale,
            documentWidth: document.documentElement.clientWidth, devicePixelRatio},
        scroll: {x: scrollX, y: scrollY},
        button: button && {...describeBox(button), pointer: pointer(button)},
        menu: describeBox(menu), ancestry,
        animations: menu?.getAnimations({subtree: true}).map(animation => animation.playState) ?? [],
        jqueryAnimated: Boolean(menu && jQuery(menu).is(':animated')),
        items: items.map(item => ({...describeBox(item), pointer: pointer(item)}))
    };
}

export function menuTextContrast(foreground, background) {
    const channels = color => color.match(/[\d.]+/g).map(Number);
    const [br, bg, bb] = channels(background);
    const [r, g, b, alpha = 1] = channels(foreground);
    const linear = channel => {
        const value = channel / 255;
        return value <= 0.04045 ? value / 12.92 : ((value + 0.055) / 1.055) ** 2.4;
    };
    const light = (red, green, blue) => 0.2126 * linear(red) + 0.7152 * linear(green) + 0.0722 * linear(blue);
    const panel = light(br, bg, bb);
    const text = light(r * alpha + br * (1 - alpha), g * alpha + bg * (1 - alpha), b * alpha + bb * (1 - alpha));
    return (Math.max(panel, text) + 0.05) / (Math.min(panel, text) + 0.05);
}

export function observeTagDraws() {
    const trace = [];
    const scope = '#asset-data-table';
    const node = document.querySelector(scope);
    const originalContent = document.querySelector('#asset-management-content');
    const compact = request => request && ({
        draw: request.draw, search: request.search?.value, mode: request.searchBy,
        filter: request.type, start: request.start, length: request.length
    });
    const record = (event, details) => trace.push({event, ms: Math.round(performance.now()), ...details});
    jQuery(document).on('asset:contentUpdated.tagTrace', () => record('content replaced'));
    jQuery(document).on('preXhr.dt.tagTrace xhr.dt.tagTrace draw.dt.tagTrace processing.dt.tagTrace', scope,
        function (event, settings, value) {
            const data = event.type === 'xhr' && value;
            record(event.type, {
                draw: settings.iDraw, replacement: this !== node,
                busy: event.type === 'processing' ? value : undefined,
                response: data ? {draw: data.draw, filtered: data.recordsFiltered,
                    rows: data.data?.map(row => ({id: row.id, asset: row.assetNumber, type: row.deviceType}))} : undefined
            });
        });
    jQuery(document).on('ajaxSend.tagTrace ajaxComplete.tagTrace', (event, xhr, options) => {
        if (options.data instanceof FormData && options.data.get('action') === 'tags') {
            record(event.type === 'ajaxSend' ? 'tag POST' : 'tag response', {status: xhr.status});
            return;
        }
        const url = new URL(options.url, location.href);
        if (url.searchParams.get('table') !== 'assets') return;
        const parameters = url.searchParams.get('parameters') ?? new URLSearchParams(options.data).get('parameters');
        if (parameters) record(event.type === 'ajaxSend' ? 'request' : 'response', {
            request: compact(JSON.parse(parameters)), status: xhr.status
        });
    });
    window.tagDrawTrace = trace;
    window.readTagTable = () => {
        const current = document.querySelector(scope);
        if (!current || !jQuery.fn.dataTable.isDataTable(current)) return null;
        const grid = jQuery(current).DataTable();
        const last = document.querySelector('#asset-table-request');
        const request = last && JSON.parse(last.value);
        return {
            replaced: originalContent !== document.querySelector('#asset-management-content'),
            initialized: grid.ready(), input: document.querySelector('#asset-data-table_wrapper input[type=search]')?.value,
            mode: document.querySelector('#asset-search-mode').value, filter: document.querySelector('#asset-type-filter').value,
            search: grid.search(), request: compact(request), counts: grid.page.info(),
            rows: grid.data().toArray().map(row => ({id: row.id, asset: row.assetNumber, type: row.deviceType}))
        };
    };
}
