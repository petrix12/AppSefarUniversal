(() => {
    'use strict';

    const bootstrapNode = document.getElementById('analytics-bootstrap');
    const app = document.getElementById('analytics-app');
    if (!bootstrapNode || !app) return;

    let bootstrap;
    try { bootstrap = JSON.parse(bootstrapNode.textContent || '{}'); }
    catch { return; }

    const state = { modules: bootstrap.modules || [], fields: [], reports: bootstrap.reports || [], dashboards: bootstrap.dashboards || [], preview: null, activeReportId: null, dashboard: null, request: 0, catalogRequest: 0 };
    const $ = (selector, root = app) => root.querySelector(selector);
    const $$ = (selector, root = app) => [...root.querySelectorAll(selector)];
    const urls = bootstrap.urls || {};
    const palette = ['#087f82', '#17324f', '#76aeb0', '#b77638', '#69829a', '#6d8b61', '#9277a3', '#d29362'];

    function element(tag, className, text) {
        const node = document.createElement(tag);
        if (className) node.className = className;
        if (text !== undefined && text !== null) node.textContent = String(text);
        return node;
    }

    function alertMessage(message, kind = 'success') {
        const alert = $('#analytics-alert');
        alert.textContent = message;
        alert.className = `analytics-alert is-${kind}`;
        alert.hidden = false;
    }

    function clearAlert() {
        const alert = $('#analytics-alert');
        alert.hidden = true;
        alert.textContent = '';
    }

    async function api(url, options = {}) {
        if (!url) throw new Error('La dirección de esta acción no está configurada.');
        const headers = { Accept: 'application/json', ...(options.headers || {}) };
        if (options.body !== undefined) {
            headers['Content-Type'] = 'application/json';
        }
        if (!['GET', 'HEAD'].includes((options.method || 'GET').toUpperCase())) headers['X-CSRF-TOKEN'] = bootstrap.csrf || '';
        const response = await fetch(url, { credentials: 'same-origin', ...options, headers });
        if (!response.ok) {
            let message = `No se pudo completar la acción (${response.status}).`;
            try {
                const data = await response.json();
                message = Object.values(data.errors || {}).flat().join(' ') || data.message || message;
            } catch { /* El servidor puede devolver una respuesta sin JSON. */ }
            throw new Error(message);
        }
        return response;
    }

    async function json(url, method = 'GET', body) {
        const response = await api(url, { method, ...(body === undefined ? {} : { body: JSON.stringify(body) }) });
        return response.json();
    }

    function endpoint(template, value) {
        return String(template || '').replace('{module}', encodeURIComponent(value)).replace('{id}', encodeURIComponent(value));
    }

    function resourceUrl(template, id, suffix = '') {
        const base = String(template || '').replace(/\/$/, '');
        return base.includes('{id}') ? base.replace('{id}', encodeURIComponent(id)) + suffix : `${base}/${encodeURIComponent(id)}${suffix}`;
    }

    function replaceOptions(select, items, placeholder, valueKey = 'key', labelKey = 'label', keepValue = false) {
        const oldValue = keepValue ? select.value : '';
        select.replaceChildren(new Option(placeholder, ''));
        for (const item of items) select.add(new Option(item[labelKey] ?? item.name ?? item.key, item[valueKey] ?? item.id));
        if (oldValue && [...select.options].some(option => option.value === oldValue)) select.value = oldValue;
    }

    function fieldByKey(key) { return state.fields.find(field => field.key === key); }

    function syncPresentation() {
        const summary = $('#analytics-mode').value === 'summary';
        $('#analytics-detail-columns').hidden = summary;
        $('#analytics-aggregate-fields').hidden = !summary;
        $('#analytics-group').disabled = !summary;
        $('#analytics-aggregate').disabled = !summary;
        $('#analytics-metric-field').disabled = !summary || $('#analytics-aggregate').value === 'count';
    }

    function initModules() {
        replaceOptions($('#analytics-module'), state.modules, 'Seleccionar módulo...', 'key', 'label');
        state.reports = Array.isArray(state.reports) ? state.reports : [];
        state.dashboards = Array.isArray(state.dashboards) ? state.dashboards : [];
        renderReports();
        renderDashboardOptions();
    }

    async function loadCatalog(moduleKey) {
        const requestId = ++state.catalogRequest;
        state.fields = [];
        $('#analytics-filters').replaceChildren();
        clearResult();
        renderFieldControls();
        if (!moduleKey) return true;
        $('#analytics-field-search').value = '';
        const module = state.modules.find(item => item.key === moduleKey);
        let response;
        try { response = await json(endpoint(urls.catalog, moduleKey)); }
        catch (error) {
            if (requestId !== state.catalogRequest) return false;
            throw error;
        }
        if (requestId !== state.catalogRequest || $('#analytics-module').value !== moduleKey) return false;
        state.fields = response.fields || [];
        if (response.label && module) module.label = response.label;
        renderFieldControls();
        return true;
    }

    function renderFieldControls(selected = []) {
        syncPresentation();
        const container = $('#analytics-columns');
        container.replaceChildren();
        const group = $('#analytics-group');
        const sort = $('#analytics-sort');
        const metric = $('#analytics-metric-field');
        if (!state.fields.length) {
            container.append(element('p', 'analytics-help', 'Selecciona un módulo para cargar sus campos.'));
            $('#analytics-field-search').disabled = true;
            $('#analytics-select-fields').disabled = true;
            $('#analytics-clear-fields').disabled = true;
            $('#analytics-field-count').textContent = '0 / 50';
            replaceOptions(group, [], 'Sin agrupación');
            replaceOptions(sort, [], 'Sin orden');
            replaceOptions(metric, [], 'Seleccionar campo...');
            return;
        }
        const chosen = new Set(selected);
        for (const field of state.fields) {
            const label = element('label', 'analytics-choice');
            label.dataset.fieldSearch = `${field.label} ${field.key}`.toLocaleLowerCase();
            const checkbox = document.createElement('input');
            checkbox.type = 'checkbox'; checkbox.name = 'columns'; checkbox.value = field.key;
            checkbox.checked = chosen.has(field.key);
            label.append(checkbox, element('span', '', field.label));
            container.append(label);
        }
        $('#analytics-field-search').disabled = false;
        $('#analytics-select-fields').disabled = false;
        $('#analytics-clear-fields').disabled = false;
        updateFieldCount();
        replaceOptions(group, state.fields, 'Sin agrupación', 'key', 'label', true);
        if ($('#analytics-mode').value === 'summary') {
            const oldSort = sort.value;
            sort.replaceChildren(new Option('Orden predeterminado', ''), new Option('Grupo', 'group'), new Option('Valor', 'value'));
            if ([...sort.options].some(option => option.value === oldSort)) sort.value = oldSort;
        } else replaceOptions(sort, state.fields, 'Sin orden', 'key', 'label', true);
        replaceOptions(metric, state.fields.filter(field => field.type === 'number'), 'Seleccionar campo...', 'key', 'label', true);
    }

    function filterControl(parent, labelText, control) {
        const label = element('label', '', labelText);
        label.append(control);
        parent.append(label);
    }

    function addFilter(initial = {}) {
        if (!state.fields.length) { alertMessage('Selecciona un módulo antes de añadir filtros.', 'error'); return; }
        const row = element('div', 'analytics-filter');
        const field = document.createElement('select'); field.className = 'analytics-control';
        replaceOptions(field, state.fields, 'Campo...', 'key', 'label');
        fieldControlSync(field, initial.field || '');
        const operator = document.createElement('select'); operator.className = 'analytics-control';
        const operators = [
            ['eq', 'Igual a'], ['neq', 'Distinto de'], ['contains', 'Contiene'], ['not_contains', 'No contiene'],
            ['gt', 'Mayor que'], ['gte', 'Mayor o igual'], ['lt', 'Menor que'], ['lte', 'Menor o igual'],
            ['between', 'Entre'], ['in', 'Está en la lista'], ['empty', 'Está vacío'], ['not_empty', 'No está vacío'],
        ];
        operators.forEach(([value, label]) => operator.add(new Option(label, value)));
        operator.value = initial.operator || 'eq';
        const valueBox = element('div', 'analytics-filter-value');
        const remove = document.createElement('button'); remove.type = 'button'; remove.className = 'analytics-filter-remove'; remove.setAttribute('aria-label', 'Quitar filtro'); remove.textContent = '×';
        filterControl(row, 'Campo', field); filterControl(row, 'Condición', operator); row.append(valueBox, remove);
        const drawValue = () => {
            valueBox.replaceChildren();
            const fieldInfo = fieldByKey(field.value);
            const op = operator.value;
            if (op === 'empty' || op === 'not_empty') return;
            let input;
            if (op === 'between') {
                const wrap = element('div', 'analytics-filter-range');
                const type = fieldInfo?.type === 'date' ? 'date' : fieldInfo?.type === 'number' ? 'number' : 'text';
                const first = document.createElement('input'); first.className = 'analytics-control'; first.type = type; first.setAttribute('aria-label', 'Desde');
                const second = document.createElement('input'); second.className = 'analytics-control'; second.type = type; second.setAttribute('aria-label', 'Hasta');
                const values = Array.isArray(initial.value) ? initial.value : typeof initial.value === 'string' ? initial.value.split(',') : [];
                first.value = values[0] || ''; second.value = values[1] || '';
                wrap.append(first, second); valueBox.append(wrap); return;
            }
            input = document.createElement('input'); input.className = 'analytics-control';
            input.type = fieldInfo?.type === 'date' ? 'date' : fieldInfo?.type === 'number' ? 'number' : 'text';
            if (op === 'in') input.placeholder = 'Valores separados por coma';
            if (Array.isArray(initial.value)) input.value = initial.value.join(', ');
            else input.value = initial.value ?? '';
            valueBox.append(input);
        };
        field.addEventListener('change', drawValue); operator.addEventListener('change', drawValue);
        remove.addEventListener('click', () => row.remove());
        drawValue(); $('#analytics-filters').append(row);
    }

    function fieldControlSync(control, value) { control.value = value; }

    function updateFieldCount() {
        const count = $$('input[name="columns"]:checked').length;
        $('#analytics-field-count').textContent = `${count} / 50 seleccionados`;
        $('#analytics-field-count').classList.toggle('is-over-limit', count > 50);
    }

    function readFilters() {
        return $$('.analytics-filter').map((row, index) => {
            const selects = row.querySelectorAll('select');
            const field = selects[0].value; const operator = selects[1].value;
            if (!field) throw new Error(`Selecciona un campo en el filtro ${index + 1}, o quítalo.`);
            let value = null;
            const inputs = [...row.querySelectorAll('.analytics-filter-value input')];
            if (operator === 'between') {
                const range = inputs.map(input => input.value.trim());
                if (range.length !== 2 || range.some(item => !item)) throw new Error(`Completa los dos valores del filtro ${index + 1}.`);
                value = range.join(',');
            } else if (operator === 'in') {
                const values = (inputs[0]?.value || '').split(',').map(item => item.trim()).filter(Boolean);
                if (!values.length) throw new Error(`Escribe uno o más valores para el filtro ${index + 1}.`);
                value = values.join(',');
            } else if (!['empty', 'not_empty'].includes(operator)) {
                value = (inputs[0]?.value ?? '').trim();
                if (!value) throw new Error(`Escribe un valor para el filtro ${index + 1}, o quítalo.`);
            }
            return { field, operator, value };
        });
    }

    function readDefinition() {
        const module = $('#analytics-module').value;
        const columns = $$('input[name="columns"]:checked').map(input => input.value);
        const mode = $('#analytics-mode').value;
        if (!module) throw new Error('Selecciona un módulo.');
        if (mode === 'detail' && !columns.length) throw new Error('Selecciona al menos una columna para el detalle.');
        const aggregate = $('#analytics-aggregate').value;
        const groupBy = $('#analytics-group').value || null;
        const metricField = $('#analytics-metric-field').value || null;
        if (mode === 'summary' && aggregate !== 'count' && !metricField) throw new Error('Selecciona el campo numérico para el cálculo.');
        if (mode === 'detail' && columns.length > 50) throw new Error('Selecciona como máximo 50 columnas para el detalle.');
        return {
            module, mode, ...(mode === 'detail' ? { columns } : {}), filters: readFilters(), match: $('#analytics-match').value,
            group_by: mode === 'summary' ? groupBy : null,
            aggregate: mode === 'summary' ? aggregate : 'count',
            metric_field: mode === 'summary' && aggregate !== 'count' ? metricField : null,
            sort: $('#analytics-sort').value || null, direction: $('#analytics-direction').value,
            chart: $('#analytics-chart').value,
        };
    }

    function setBusy(button, busy, label = 'Cargando...') {
        if (!button) return;
        if (busy) { button.dataset.previousText = button.textContent; button.disabled = true; button.replaceChildren(element('span', 'analytics-spinner')); button.append(document.createTextNode(label)); }
        else { button.disabled = false; if (button.dataset.previousText) button.textContent = button.dataset.previousText; }
    }

    function clearResult() {
        state.preview = null; state.activeReportId = null;
        $('#analytics-result').replaceChildren(); $('#analytics-result-count').textContent = 'Sin ejecutar';
        $('#analytics-result-note').textContent = 'Configura el reporte y ejecuta la vista previa para revisar los datos.';
        $('#analytics-save-row').hidden = true;
    }

    async function preview(definition, reportName = '') {
        const button = $('#analytics-preview-button'); setBusy(button, true, 'Consultando...');
        try {
            const result = await json(urls.preview, 'POST', definition);
            state.preview = result;
            renderResult(result, definition, $('#analytics-result'));
            $('#analytics-result-count').textContent = `${Number(result.total || 0).toLocaleString('es')} registros`;
            $('#analytics-result-note').textContent = result.truncated ? 'La vista previa muestra hasta 200 filas. Exportar CSV incluye todos los resultados, hasta el límite de exportación.' : 'Vista previa completa.';
            $('#analytics-save-row').hidden = false;
            if (reportName) $('#analytics-report-name').value = reportName;
            clearAlert();
        } catch (error) { alertMessage(error.message, 'error'); }
        finally { setBusy(button, false); }
    }

    function displayValue(value) {
        if (value === null || value === undefined || value === '') return '—';
        if (typeof value === 'object') return JSON.stringify(value);
        return String(value);
    }

    function makeTable(headers, rows, target) {
        const wrap = element('div', 'analytics-table-wrap'); const table = element('table', 'analytics-table');
        const thead = document.createElement('thead'); const headerRow = document.createElement('tr');
        headers.forEach(header => headerRow.append(element('th', '', header.label || header.key)));
        thead.append(headerRow); table.append(thead);
        const tbody = document.createElement('tbody');
        rows.forEach(row => {
            const tr = document.createElement('tr');
            headers.forEach(header => tr.append(element('td', '', displayValue(row[header.key]))));
            tbody.append(tr);
        });
        table.append(tbody); wrap.append(table); target.append(wrap);
    }

    function chartRows(headers, rows) {
        if (!rows.length) return [];
        const groupKey = headers.find(header => header.key === 'group')?.key || headers[0]?.key;
        const valueKey = headers.find(header => header.key === 'value')?.key || headers[1]?.key;
        if (headers.length === 1 && headers[0]?.key === 'value') return rows.map((row, index) => ({ label: `Resultado ${index + 1}`, value: Number(row.value) || 0 }));
        return rows.map(row => ({ label: displayValue(row[groupKey]), value: Number(row[valueKey]) || 0 }));
    }

    function renderBars(headers, rows, target) {
        const data = chartRows(headers, rows).slice(0, 18); const max = Math.max(...data.map(item => Math.abs(item.value)), 1);
        const chart = element('div', 'analytics-bar-chart');
        data.forEach(item => {
            const row = element('div', 'analytics-bar-row');
            const label = element('span', 'analytics-bar-label', item.label); label.title = item.label;
            row.append(label);
            const track = element('div', 'analytics-bar-track'); const fill = element('div', 'analytics-bar-fill'); fill.style.width = `${Math.min(100, Math.abs(item.value) / max * 100)}%`; track.append(fill);
            row.append(track, element('span', 'analytics-bar-value', item.value.toLocaleString('es'))); chart.append(row);
        });
        target.append(chart);
        if (rows.length > data.length) target.append(element('p', 'analytics-help', `Se muestran ${data.length} de ${rows.length} grupos.`));
    }

    function renderDonut(headers, rows, target) {
        const data = chartRows(headers, rows).slice(0, 8); const total = data.reduce((sum, item) => sum + Math.max(0, item.value), 0);
        if (!total) { target.append(element('p', 'analytics-empty', 'No hay valores para graficar.')); return; }
        let cursor = 0;
        const segments = data.map((item, index) => {
            const start = cursor; cursor += Math.max(0, item.value) / total * 100;
            return `${palette[index % palette.length]} ${start.toFixed(2)}% ${cursor.toFixed(2)}%`;
        });
        const layout = element('div', 'analytics-donut-layout'); const donut = element('div', 'analytics-donut'); donut.setAttribute('role', 'img'); donut.setAttribute('aria-label', `Distribución de ${total.toLocaleString('es')}`); donut.style.background = `conic-gradient(${segments.join(',')})`;
        const legend = element('ul', 'analytics-donut-legend');
        data.forEach((item, index) => { const li = document.createElement('li'); const swatch = element('span', 'analytics-donut-swatch'); swatch.style.backgroundColor = palette[index % palette.length]; li.append(swatch, document.createTextNode(`${item.label}: ${item.value.toLocaleString('es')}`)); legend.append(li); });
        layout.append(donut, legend); target.append(layout);
        if (rows.length > data.length) target.append(element('p', 'analytics-help', 'El anillo muestra los primeros 8 grupos. Usa la tabla para ver el resto.'));
    }

    function renderNumber(headers, rows, target, result) {
        const value = Number(result.metric_value ?? 0);
        const label = headers.find(header => header.key === 'value')?.label || 'Resultado';
        const box = element('div', 'analytics-number'); box.append(element('strong', '', value.toLocaleString('es', { maximumFractionDigits: 2 })), element('span', '', label)); target.append(box);
    }

    function renderResult(result, definition, target) {
        target.replaceChildren();
        const headers = result.headers || []; const rows = result.rows || [];
        if (!rows.length) { target.append(element('p', 'analytics-empty', 'No hay registros que coincidan con esta consulta.')); return; }
        const chart = definition?.chart || 'table';
        if (chart === 'bar' && definition?.mode === 'summary') renderBars(headers, rows, target);
        else if (chart === 'donut' && definition?.mode === 'summary') renderDonut(headers, rows, target);
        else if (chart === 'number' && definition?.mode === 'summary') renderNumber(headers, rows, target, result);
        else makeTable(headers, rows, target);
    }

    async function exportCsv() {
        try {
            const definition = readDefinition(); const response = await api(urls.export, { method: 'POST', body: JSON.stringify(definition), headers: { 'Content-Type': 'application/json', 'X-CSRF-TOKEN': bootstrap.csrf || '' } });
            const blob = await response.blob(); const disposition = response.headers.get('Content-Disposition') || ''; const filename = disposition.match(/filename="?([^";]+)"?/i)?.[1] || 'reporte.csv';
            const link = document.createElement('a'); const href = URL.createObjectURL(blob); link.href = href; link.download = filename; document.body.append(link); link.click(); link.remove(); URL.revokeObjectURL(href);
            alertMessage('El archivo CSV está listo para descargar.', 'success');
        } catch (error) { alertMessage(error.message, 'error'); }
    }

    async function saveReport() {
        const name = $('#analytics-report-name').value.trim();
        if (!name) { $('#analytics-report-name').focus(); alertMessage('Escribe un nombre para el reporte.', 'error'); return; }
        try {
            const definition = readDefinition();
            const report = await json(state.activeReportId ? resourceUrl(urls.reports, state.activeReportId) : urls.reports, state.activeReportId ? 'PUT' : 'POST', { name, definition });
            const id = report.id;
            state.reports = [report, ...state.reports.filter(item => String(item.id) !== String(id))];
            state.activeReportId = id; renderReports(); renderWidgetReportOptions();
            alertMessage('Reporte guardado.', 'success');
        } catch (error) { alertMessage(error.message, 'error'); }
    }

    function renderReports() {
        const list = $('#analytics-reports-list'); list.replaceChildren();
        if (!state.reports.length) { list.append(element('p', 'analytics-empty', 'Aún no hay reportes guardados. Crea un reporte y guárdalo para volver a usarlo.')); return; }
        state.reports.forEach(report => {
            const item = element('article', 'analytics-saved-item'); const info = document.createElement('div'); info.append(element('h4', '', report.name || 'Reporte sin nombre'));
            const module = state.modules.find(entry => entry.key === report.definition?.module); info.append(element('p', '', module?.label || report.definition?.module || 'Reporte'));
            const actions = element('div', 'analytics-saved-actions');
            const open = element('button', 'analytics-button analytics-button--outline analytics-button--small', 'Abrir'); open.type = 'button'; open.addEventListener('click', () => openReport(report));
            const remove = element('button', 'analytics-button analytics-button--danger analytics-button--small', 'Eliminar'); remove.type = 'button'; remove.addEventListener('click', () => deleteReport(report));
            actions.append(open, remove); item.append(info, actions); list.append(item);
        });
    }

    async function openReport(report) {
        const definition = report.definition || {};
        try {
            $('#analytics-module').value = definition.module || '';
            const loaded = await loadCatalog(definition.module);
            if (!loaded) return;
            $('#analytics-mode').value = definition.mode || 'detail';
            renderFieldControls(definition.columns || []);
            $('#analytics-match').value = definition.match || 'all'; $('#analytics-group').value = definition.group_by || '';
            $('#analytics-aggregate').value = definition.aggregate || 'count'; $('#analytics-metric-field').value = definition.metric_field || '';
            syncPresentation();
            $('#analytics-sort').value = definition.sort || ''; $('#analytics-direction').value = definition.direction || 'asc'; $('#analytics-chart').value = definition.chart || 'table';
            $('#analytics-filters').replaceChildren(); (definition.filters || []).forEach(filter => addFilter(filter));
            $('#analytics-report-name').value = report.name || ''; state.activeReportId = report.id;
            switchView('builder'); await preview(definition, report.name || ''); state.activeReportId = report.id;
        } catch (error) { alertMessage(error.message, 'error'); }
    }

    async function deleteReport(report) {
        if (!window.confirm(`¿Eliminar el reporte “${report.name}”?`)) return;
        try {
            await json(resourceUrl(urls.reports, report.id), 'DELETE');
            state.reports = state.reports.filter(item => String(item.id) !== String(report.id)); renderReports(); renderWidgetReportOptions(); alertMessage('Reporte eliminado.', 'success');
        } catch (error) { alertMessage(error.message, 'error'); }
    }

    async function refreshReports() { renderReports(); renderWidgetReportOptions(); }

    function renderDashboardOptions() {
        replaceOptions($('#analytics-dashboard-select'), state.dashboards, 'Seleccionar tablero...', 'id', 'name');
        renderWidgetReportOptions();
    }

    function renderWidgetReportOptions() {
        replaceOptions($('#analytics-widget-report'), state.reports, 'Seleccionar reporte...', 'id', 'name');
    }

    async function refreshDashboards() { renderDashboardOptions(); }

    async function createDashboard(event) {
        event.preventDefault(); const name = $('#analytics-dashboard-name').value.trim();
        if (!name) return;
        try {
            const dashboard = await json(urls.dashboards, 'POST', { name });
            state.dashboards.unshift(dashboard); renderDashboardOptions(); $('#analytics-dashboard-select').value = dashboard.id; $('#analytics-dashboard-name').value = ''; await loadDashboard(dashboard.id); alertMessage('Tablero creado.', 'success');
        } catch (error) { alertMessage(error.message, 'error'); }
    }

    async function loadDashboard(id) {
        const content = $('#analytics-dashboard-content'); content.replaceChildren();
        state.dashboard = null; $('#analytics-widget-picker').hidden = !id; $('#analytics-dashboard-delete').disabled = !id;
        if (!id) return;
        try {
            const dashboard = await json(resourceUrl(urls.dashboards, id));
            state.dashboard = dashboard; $('#analytics-dashboard-delete').disabled = false;
            const widgets = dashboard.widgets || [];
            if (!widgets.length) { content.append(element('p', 'analytics-empty', 'Este tablero aún no tiene reportes. Añade uno guardado para empezar.')); return; }
            widgets.forEach(widget => renderWidget(widget, content));
        } catch (error) { alertMessage(error.message, 'error'); }
    }

    function renderWidget(widget, content) {
        const card = element('article', 'analytics-widget');
        const header = element('header', 'analytics-widget-head'); header.append(element('h4', '', widget.report?.name || 'Reporte'));
        const remove = element('button', 'analytics-filter-remove', '×'); remove.type = 'button'; remove.setAttribute('aria-label', 'Quitar reporte del tablero'); remove.addEventListener('click', () => deleteWidget(widget)); header.append(remove);
        const body = element('div', 'analytics-widget-body');
        if (widget.error) body.append(element('p', 'analytics-widget-error', widget.error));
        else if (widget.result) {
            renderResult(widget.result, widget.report?.definition || {}, body);
            if (widget.result.truncated) body.append(element('p', 'analytics-result-note', 'Este widget muestra solo las primeras 200 filas. Los gráficos usan únicamente esos datos; añade filtros para acotar el resultado.'));
        }
        else body.append(element('p', 'analytics-empty', 'Este reporte no devolvió resultados.'));
        card.append(header, body); content.append(card);
    }

    async function deleteWidget(widget) {
        if (!state.dashboard) return;
        try {
            await json(resourceUrl(urls.dashboards, state.dashboard.id, `/widgets/${encodeURIComponent(widget.id)}`), 'DELETE');
            await loadDashboard(state.dashboard.id); alertMessage('Reporte quitado del tablero.', 'success');
        } catch (error) { alertMessage(error.message, 'error'); }
    }

    async function addWidget() {
        if (!state.dashboard) return;
        const reportId = $('#analytics-widget-report').value;
        if (!reportId) { alertMessage('Selecciona un reporte guardado.', 'error'); return; }
        try {
            const url = resourceUrl(urls.dashboards, state.dashboard.id, '/widgets');
            await json(url, 'POST', { report_id: reportId }); await loadDashboard(state.dashboard.id); alertMessage('Reporte añadido al tablero.', 'success');
        } catch (error) { alertMessage(error.message, 'error'); }
    }

    async function deleteDashboard() {
        if (!state.dashboard || !window.confirm(`¿Eliminar el tablero “${state.dashboard.name}”?`)) return;
        const id = state.dashboard.id;
        try {
            await json(resourceUrl(urls.dashboards, id), 'DELETE'); state.dashboards = state.dashboards.filter(item => String(item.id) !== String(id)); state.dashboard = null; renderDashboardOptions(); $('#analytics-dashboard-content').replaceChildren(); $('#analytics-dashboard-delete').disabled = true; $('#analytics-widget-picker').hidden = true; alertMessage('Tablero eliminado.', 'success');
        } catch (error) { alertMessage(error.message, 'error'); }
    }

    async function presetOwners() {
        const module = state.modules.find(item => item.key === 'clients');
        if (!module) { alertMessage('El módulo de clientes no está disponible.', 'error'); return; }
        try {
            $('#analytics-module').value = 'clients';
            const portfolio = state.modules.some(module => module.key === 'owner_portfolio');
            $('#analytics-module').value = portfolio ? 'owner_portfolio' : 'clients';
            const loaded = await loadCatalog($('#analytics-module').value);
            if (!loaded) return;
            const ownerField = state.fields.find(field => field.key === 'owner_name');
            if (!ownerField) throw new Error('El campo de propietario no está disponible en clientes.');
            $('#analytics-mode').value = 'summary'; $('#analytics-group').value = 'owner_name'; $('#analytics-aggregate').value = portfolio ? 'sum' : 'count'; $('#analytics-metric-field').value = portfolio ? 'client_count' : '';
            syncPresentation();
            $('#analytics-sort').value = 'value'; $('#analytics-direction').value = 'desc'; $('#analytics-chart').value = 'bar';
            $('#analytics-filters').replaceChildren(); renderFieldControls([]); $('#analytics-group').value = 'owner_name'; $('#analytics-sort').value = 'value';
            switchView('builder'); await preview(readDefinition(), 'Clientes por propietario');
        } catch (error) { alertMessage(error.message, 'error'); }
    }

    function switchView(name) {
        $$('.analytics-tab').forEach(tab => { const active = tab.dataset.view === name; tab.classList.toggle('is-active', active); if (active) tab.setAttribute('aria-current', 'page'); else tab.removeAttribute('aria-current'); });
        $$('.analytics-view').forEach(panel => { const active = panel.dataset.panel === name; panel.classList.toggle('is-active', active); panel.hidden = !active; });
        if (name === 'reports') refreshReports();
        if (name === 'dashboards') refreshDashboards();
    }

    $('#analytics-module').addEventListener('change', event => loadCatalog(event.target.value).catch(error => alertMessage(error.message, 'error')));
    $('#analytics-field-search').addEventListener('input', event => {
        const query = event.target.value.trim().toLocaleLowerCase();
        $$('.analytics-choice').forEach(label => { label.hidden = query !== '' && !label.dataset.fieldSearch.includes(query); });
    });
    $('#analytics-columns').addEventListener('change', event => {
        if (event.target.matches('input[name="columns"]')) updateFieldCount();
    });
    $('#analytics-select-fields').addEventListener('click', () => {
        const visible = $$('.analytics-choice:not([hidden]) input[name="columns"]:not(:checked)');
        const remaining = Math.max(0, 50 - $$('input[name="columns"]:checked').length);
        visible.slice(0, remaining).forEach(input => { input.checked = true; });
        updateFieldCount();
        if (visible.length > remaining) alertMessage('Se seleccionaron hasta 50 columnas, el máximo admitido por reporte.', 'error');
        else clearAlert();
    });
    $('#analytics-clear-fields').addEventListener('click', () => {
        $$('input[name="columns"]:checked').forEach(input => { input.checked = false; });
        updateFieldCount();
    });
    $('#analytics-add-filter').addEventListener('click', () => addFilter());
    $('#analytics-mode').addEventListener('change', event => {
        syncPresentation();
        const summary = event.target.value === 'summary';
        $('#analytics-group').disabled = !summary; $('#analytics-aggregate').disabled = !summary; $('#analytics-metric-field').disabled = !summary;
        const sort = $('#analytics-sort'); const current = sort.value;
        if (summary) sort.replaceChildren(new Option('Orden predeterminado', ''), new Option('Grupo', 'group'), new Option('Valor', 'value'));
        else replaceOptions(sort, state.fields, 'Sin orden', 'key', 'label');
        if ([...sort.options].some(option => option.value === current)) sort.value = current;
    });
    $('#analytics-form').addEventListener('submit', event => { event.preventDefault(); try { preview(readDefinition()); } catch (error) { alertMessage(error.message, 'error'); } });
    $('#analytics-export').addEventListener('click', exportCsv);
    $('#analytics-save').addEventListener('click', saveReport);
    $('#analytics-aggregate').addEventListener('change', syncPresentation);
    $('#analytics-reset').addEventListener('click', () => { $('#analytics-module').value = ''; $('#analytics-mode').value = 'detail'; $('#analytics-match').value = 'all'; $('#analytics-chart').value = 'table'; loadCatalog(''); clearAlert(); });
    $('#analytics-dashboard-create').addEventListener('submit', createDashboard);
    $('#analytics-dashboard-select').addEventListener('change', event => loadDashboard(event.target.value));
    $('#analytics-dashboard-delete').addEventListener('click', deleteDashboard);
    $('#analytics-widget-add').addEventListener('click', addWidget);
    $('#analytics-preset').addEventListener('click', presetOwners);
    $$('.analytics-tab').forEach(tab => tab.addEventListener('click', () => switchView(tab.dataset.view)));

    initModules(); renderFieldControls();
    if (urls.reports) refreshReports();
    if (urls.dashboards) refreshDashboards();
})();
