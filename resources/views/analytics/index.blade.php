@extends('adminlte::page')

@section('title', 'Reportes y análisis')

@section('content_header')
    <h1 class="analytics-page-heading">Reportes y análisis</h1>
@stop

@section('content')
    <main id="analytics-app" class="analytics-app" aria-labelledby="analytics-title">
        <script type="application/json" id="analytics-bootstrap">@json($analyticsBootstrap ?? [])</script>
        <header class="analytics-intro">
            <div>
                <h2 id="analytics-title">Explora tus datos</h2>
                <p class="analytics-lead">Crea reportes por módulo, guárdalos y combínalos en tableros de seguimiento.</p>
            </div>
            <button type="button" class="analytics-button analytics-button--quiet" id="analytics-preset">
                <span aria-hidden="true">↗</span> Clientes por propietario
            </button>
        </header>

        <nav class="analytics-tabs" aria-label="Áreas de análisis">
            <button type="button" class="analytics-tab is-active" data-view="builder" aria-current="page">Crear reporte</button>
            <button type="button" class="analytics-tab" data-view="reports">Reportes guardados</button>
            <button type="button" class="analytics-tab" data-view="dashboards">Tableros</button>
        </nav>

        <div id="analytics-alert" class="analytics-alert" role="status" aria-live="polite" hidden></div>

        <section class="analytics-view is-active" data-panel="builder" aria-label="Crear reporte">
            <div class="analytics-builder-layout">
                <form class="analytics-panel analytics-builder" id="analytics-form">
                    <div class="analytics-panel-heading">
                        <div><span class="analytics-step">Diseño del reporte</span><h3>Define la consulta</h3></div>
                        <button type="button" class="analytics-link-button" id="analytics-reset">Limpiar</button>
                    </div>
                    <label class="analytics-field-label" for="analytics-module">Módulo</label>
                    <select id="analytics-module" class="analytics-control" required><option value="">Seleccionar módulo...</option></select>

                    <div id="analytics-detail-columns">
                    <div class="analytics-section-label">Columnas del resultado</div>
                    <div class="analytics-field-tools">
                        <label class="analytics-visually-hidden" for="analytics-field-search">Buscar campos</label>
                        <input id="analytics-field-search" class="analytics-control" type="search" autocomplete="off" placeholder="Buscar campo..." disabled>
                        <button type="button" class="analytics-link-button" id="analytics-select-fields" disabled>Seleccionar visibles</button>
                        <button type="button" class="analytics-link-button" id="analytics-clear-fields" disabled>Quitar selección</button>
                        <span id="analytics-field-count" class="analytics-count" aria-live="polite">0 / 50</span>
                    </div>
                    <fieldset class="analytics-choice-group" id="analytics-columns" aria-label="Columnas del reporte">
                        <p class="analytics-help">Selecciona un módulo para cargar sus campos.</p>
                    </fieldset>
                    </div>

                    <div class="analytics-rule"></div>
                    <div class="analytics-panel-heading analytics-panel-heading--small">
                        <div><span class="analytics-step">Condiciones</span><h3>Filtra los registros</h3></div>
                        <button type="button" class="analytics-button analytics-button--small analytics-button--outline" id="analytics-add-filter">Añadir filtro</button>
                    </div>
                    <div id="analytics-filters" class="analytics-filters"></div>
                    <label class="analytics-field-label" for="analytics-match">Coincidir condiciones</label>
                    <select id="analytics-match" class="analytics-control analytics-control--compact"><option value="all">Todas</option><option value="any">Cualquiera</option></select>

                    <div class="analytics-rule"></div>
                    <div class="analytics-panel-heading analytics-panel-heading--small">
                        <div><span class="analytics-step">Presentación</span><h3>Resumen y visualización</h3></div>
                    </div>
                    <div class="analytics-inline-fields">
                        <label class="analytics-field-label">Tipo de reporte
                            <select id="analytics-mode" class="analytics-control"><option value="detail">Detalle</option><option value="summary">Resumen</option></select>
                        </label>
                        <label class="analytics-field-label">Agrupar por
                            <select id="analytics-group" class="analytics-control"><option value="">Sin agrupación</option></select>
                        </label>
                    </div>
                    <div class="analytics-inline-fields" id="analytics-aggregate-fields">
                        <label class="analytics-field-label">Cálculo
                            <select id="analytics-aggregate" class="analytics-control"><option value="count">Cantidad</option><option value="sum">Suma</option><option value="avg">Promedio</option><option value="min">Mínimo</option><option value="max">Máximo</option></select>
                        </label>
                        <label class="analytics-field-label">Campo numérico
                            <select id="analytics-metric-field" class="analytics-control"><option value="">Seleccionar campo...</option></select>
                        </label>
                    </div>
                    <div class="analytics-inline-fields">
                        <label class="analytics-field-label">Ordenar por
                            <select id="analytics-sort" class="analytics-control"><option value="">Sin orden</option></select>
                        </label>
                        <label class="analytics-field-label">Dirección
                            <select id="analytics-direction" class="analytics-control"><option value="asc">Ascendente</option><option value="desc">Descendente</option></select>
                        </label>
                    </div>
                    <label class="analytics-field-label" for="analytics-chart">Visualización</label>
                    <select id="analytics-chart" class="analytics-control"><option value="table">Tabla</option><option value="bar">Barras</option><option value="donut">Anillo</option><option value="number">Indicador</option></select>
                    <div class="analytics-actions">
                        <button type="submit" class="analytics-button analytics-button--primary" id="analytics-preview-button">Vista previa</button>
                        <button type="button" class="analytics-button analytics-button--outline" id="analytics-export">Exportar CSV</button>
                    </div>
                </form>

                <section class="analytics-panel analytics-results" aria-labelledby="analytics-results-title">
                    <div class="analytics-panel-heading">
                        <div><span class="analytics-step">Resultado</span><h3 id="analytics-results-title">Vista previa</h3></div>
                        <span id="analytics-result-count" class="analytics-count" aria-live="polite">Sin ejecutar</span>
                    </div>
                    <div id="analytics-result-note" class="analytics-result-note">Configura el reporte y ejecuta la vista previa para revisar los datos.</div>
                    <div id="analytics-result" class="analytics-result-content"></div>
                    <div class="analytics-save-row" id="analytics-save-row" hidden>
                        <label class="analytics-field-label" for="analytics-report-name">Nombre del reporte</label>
                        <div class="analytics-save-controls"><input id="analytics-report-name" class="analytics-control" type="text" maxlength="120" placeholder="Ej. Clientes activos por propietario"><button class="analytics-button analytics-button--primary" id="analytics-save" type="button">Guardar reporte</button></div>
                    </div>
                </section>
            </div>
        </section>

        <section class="analytics-view" data-panel="reports" aria-label="Reportes guardados" hidden>
            <div class="analytics-panel">
                <div class="analytics-panel-heading"><div><span class="analytics-step">Biblioteca</span><h3>Reportes guardados</h3></div></div>
                <div id="analytics-reports-list" class="analytics-saved-list"></div>
            </div>
        </section>

        <section class="analytics-view" data-panel="dashboards" aria-label="Tableros" hidden>
            <div class="analytics-panel">
                <div class="analytics-panel-heading"><div><span class="analytics-step">Seguimiento</span><h3>Tableros</h3></div></div>
                <form id="analytics-dashboard-create" class="analytics-dashboard-create"><label class="analytics-field-label" for="analytics-dashboard-name">Nuevo tablero</label><div class="analytics-save-controls"><input id="analytics-dashboard-name" class="analytics-control" maxlength="120" required placeholder="Ej. Seguimiento comercial"><button class="analytics-button analytics-button--primary" type="submit">Crear tablero</button></div></form>
                <div class="analytics-dashboard-toolbar"><label for="analytics-dashboard-select" class="analytics-field-label">Tablero activo</label><select id="analytics-dashboard-select" class="analytics-control"><option value="">Seleccionar tablero...</option></select><button id="analytics-dashboard-delete" class="analytics-button analytics-button--danger analytics-button--small" type="button" disabled>Eliminar tablero</button></div>
                <div id="analytics-widget-picker" class="analytics-widget-picker" hidden><label for="analytics-widget-report" class="analytics-field-label">Añadir reporte guardado</label><div class="analytics-save-controls"><select id="analytics-widget-report" class="analytics-control"><option value="">Seleccionar reporte...</option></select><button id="analytics-widget-add" class="analytics-button analytics-button--primary" type="button">Añadir al tablero</button></div></div>
                <div id="analytics-dashboard-content" class="analytics-dashboard-grid"></div>
            </div>
        </section>
    </main>
@stop

@push('css')
    <link rel="stylesheet" href="{{ asset('css/analytics.css') }}?v={{ filemtime(public_path('css/analytics.css')) }}">
@endpush

@push('js')
    <script src="{{ asset('js/analytics.js') }}?v={{ filemtime(public_path('js/analytics.js')) }}" defer></script>
@endpush
