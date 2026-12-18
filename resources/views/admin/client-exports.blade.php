@extends('adminlte::page')

@section('title', 'Exportar representados')

@section('content_header')
    <h1>Exportar representados</h1>
@stop

@section('content')
    <p class="text-muted">Los expedientes bloqueados quedan excluidos de la vista previa y las descargas.</p>
    <div class="client-exports">
        @if($errors->any())
            <div class="alert alert-danger" role="alert">{{ $errors->first() }}</div>
        @endif

        <p class="text-muted">Descarga los datos de los representados según su pago de registro y contrato.</p>

        @php
            $summaryLabels = [
                'all' => ['Todos los representados', 'Todos los estados'],
                'unpaid' => ['Sin pago de registro', 'PAY = 0'],
                'paid' => ['Registro pagado', 'PAY = 1'],
                'complete' => ['Registro completo', 'PAY = 2 · CONTRATO = 1'],
            ];
        @endphp

        {{-- Keep the existing one/two/four-column cards; only the table scrolls horizontally. --}}
        <div class="row">
            @foreach($groups as $group => $label)
                <div class="col-sm-6 col-xl-3 mb-3">
                    <a href="{{ route('admin.client-exports.index', ['group' => $group]) }}"
                       class="card client-export-summary h-100 mb-0"
                       @if($filters['group'] === $group) aria-current="true" @endif>
                        <div class="card-body">
                            <div class="client-export-summary-top">
                                <strong class="client-export-count">{{ number_format((int) $counts->{$group === 'all' ? 'total' : $group}) }}</strong>
                                @if($filters['group'] === $group)
                                    <i class="fas fa-check-circle" aria-hidden="true"></i>
                                @endif
                            </div>
                            <span class="client-export-summary-label">{{ $summaryLabels[$group][0] }}</span>
                            <small class="client-export-note">{{ $summaryLabels[$group][1] }}</small>
                        </div>
                    </a>
                </div>
            @endforeach
        </div>

        <div class="card">
            <div class="card-header"><h2 class="card-title">Filtros y descarga</h2></div>
            <div class="card-body">
                {{-- Fields wrap according to the available space, including beside the AdminLTE sidebar. --}}
                <form method="GET" action="{{ route('admin.client-exports.index') }}" class="client-export-form">
                    <div class="client-export-field">
                        <label for="export-group">Estado del registro</label>
                        <select id="export-group" name="group" class="form-control">
                            @foreach($groups as $group => $label)
                                <option value="{{ $group }}" @selected($filters['group'] === $group)>{{ $label }}</option>
                            @endforeach
                        </select>
                    </div>
                    <div class="client-export-field">
                        <label for="export-search">Buscar representado</label>
                        <input id="export-search" name="q" type="search" maxlength="200" class="form-control"
                               value="{{ $filters['q'] }}" placeholder="Nombre, correo, teléfono o documento">
                    </div>
                    <div class="sefar-actions client-export-filter-actions">
                        <button type="submit" class="btn sefar-button cfrSefar">Aplicar filtros</button>
                        <a href="{{ route('admin.client-exports.index') }}" class="client-export-reset">Limpiar filtros</a>
                    </div>
                    <div class="w-100 row">
                        <div class="form-group col-md-4"><label for="export-cos">Proceso COS</label><select id="export-cos" name="cos_id" class="form-control"><option value="">Todos los procesos</option>@foreach($cosOptions['processes'] as $id=>$label)<option value="{{ $id }}" @selected((string)($filters['cos_id']??'')===(string)$id)>{{ $label }}</option>@endforeach</select></div>
                        <div class="form-group col-md-4"><label for="export-step">Estatus COS</label><select id="export-step" name="cos_step_id" class="form-control"><option value="">Todos los estatus</option>@foreach($cosOptions['steps'] as $id=>$item)<option value="{{ $id }}" data-cos="{{ $item['cos_id'] }}" @selected((string)($filters['cos_step_id']??'')===(string)$id)>{{ $item['label'] }}</option>@endforeach</select></div>
                        <div class="form-group col-md-4"><label for="export-subphase">Subfase COS</label><select id="export-subphase" name="cos_subphase_id" class="form-control"><option value="">Todas las subfases</option>@foreach($cosOptions['subphases'] as $id=>$item)<option value="{{ $id }}" data-cos="{{ $item['cos_id'] }}" data-step="{{ $item['step_id'] }}" @selected((string)($filters['cos_subphase_id']??'')===(string)$id)>{{ $item['label'] }}</option>@endforeach</select></div>
                    </div>
                    <label class="w-100"><input type="checkbox" name="cos_missing" value="1" @checked($filters['cos_missing']??false)> Solo representados sin estatus COS disponible</label>
                    <div class="w-100"><h3 class="h5">Condiciones por campos</h3><select name="match" class="form-control w-auto" aria-label="Combinar condiciones"><option value="all" @selected($filters['match']==='all')>Cumple todas las condiciones</option><option value="any" @selected($filters['match']==='any')>Cumple cualquiera</option></select><div id="export-rules" class="mt-3"></div><button type="button" id="export-add-rule" class="btn btn-outline-primary">＋ Añadir condición</button><p class="small text-muted mt-2">Para «Es uno de» y «Entre», separa los valores con comas. Fechas: AAAA-MM-DD.</p></div>
                    <div class="w-100"><h3 class="h5">Columnas y orden</h3><p class="small text-muted">Arrastra las tarjetas o usa las flechas. Después aplica los filtros para actualizar la vista previa y las descargas.</p><button type="button" data-columns="all" class="btn btn-sm btn-outline-primary">Seleccionar todas</button> <button type="button" data-columns="none" class="btn btn-sm btn-outline-secondary">Quitar selección</button><div class="export-columns mt-3" id="export-columns">@foreach(array_unique(array_merge($filters['columns'],array_keys($columns))) as $key)<div class="export-column" draggable="true"><label class="mb-0">⠿ <input type="checkbox" name="columns[]" value="{{ $key }}" @checked(in_array($key,$filters['columns'],true))> {{ $columns[$key] }}</label><span><button type="button" data-move="up" aria-label="Subir {{ $columns[$key] }}">↑</button><button type="button" data-move="down" aria-label="Bajar {{ $columns[$key] }}">↓</button></span></div>@endforeach</div><button class="btn btn-primary mt-3">Aplicar selección y filtros</button></div>
                </form>

                <div class="client-export-downloads">
                    <div class="client-export-result">
                        <strong>{{ number_format($clients->total()) }} {{ $clients->total() === 1 ? 'representado encontrado' : 'representados encontrados' }}</strong>
                        <p class="client-export-note mb-0">La descarga incluye todos los resultados, aunque estén en varias páginas.</p>
                    </div>
                    <div class="sefar-actions">
                        <a href="{{ route('admin.client-exports.download', array_merge($filters,['format'=>'xlsx'])) }}" class="btn sefar-button cfrSefar">
                            <i class="fas fa-file-excel" aria-hidden="true"></i> Descargar Excel (.xlsx)
                        </a>
                        <a href="{{ route('admin.client-exports.download', array_merge($filters,['format'=>'csv'])) }}" class="btn sefar-button cfrSefar">
                            <i class="fas fa-file-csv" aria-hidden="true"></i> Descargar CSV
                        </a>
                    </div>
                </div>
                <p class="client-export-note mt-3 mb-1">Incluye datos de contacto, documento, servicio, PAY, CONTRATO y fecha de registro.</p>
                <p class="client-export-note mb-0">«Todos los representados» también incluye otros estados o registros sin estado de pago.</p>
            </div>
        </div>

        <div class="card">
            <div class="card-header"><h2 class="card-title">Vista previa de los representados</h2></div>
            <div class="card-body p-0">
                <div class="table-responsive" role="region" aria-label="Vista previa de representados" tabindex="0">
                    <table class="table table-hover mb-0">
                        <thead><tr>@foreach($export->headings() as $heading)<th>{{ $heading }}</th>@endforeach</tr></thead>
                        <tbody>@forelse($clients as $client)<tr>@foreach($export->map($client) as $value)<td>{{ filled($value)?$value:'—' }}</td>@endforeach</tr>@empty<tr><td colspan="{{ count($export->columns) }}" class="p-4 text-muted text-center">No hay representados que coincidan con los filtros.</td></tr>@endforelse</tbody>
                    </table>
                </div>
            </div>
            <div class="card-footer">{{ $clients->links() }}</div>
        </div>
    </div>
<script type="application/json" id="export-catalog">{!! json_encode(['fields'=>$fields,'operators'=>$operators,'rules'=>$filters['rules']],JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT) !!}</script>
@stop
@section('js')<script src="{{ asset('js/client-export-builder.js') }}"></script>@stop
@section('css')
    <style>
        .export-columns{max-height:420px;overflow:auto;padding:4px;display:grid;grid-template-columns:repeat(auto-fit,minmax(250px,1fr));gap:10px}.export-column{display:flex;align-items:center;justify-content:space-between;gap:8px;padding:12px;border:1px solid var(--sefar-border,#dce6ea);border-radius:10px;cursor:grab}.export-column button{border:0;background:transparent;color:var(--sefar-text,#093143)}.export-column.is-dragging{opacity:.4}.export-rule{display:grid;grid-template-columns:1fr 1fr 1.2fr auto;gap:10px;margin-bottom:12px}@media(max-width:700px){.export-rule{grid-template-columns:1fr 1fr}.export-rule input{grid-column:1/-1}}
        /* Reuse Sefar's palette, surfaces and button classes; scope layout changes to this page. */
        .client-exports .client-export-summary {
            position: relative;
            color: var(--sefar-text);
            text-decoration: none;
        }

        .client-export-summary[aria-current="true"]::before {
            position: absolute;
            inset: 0 0 auto;
            height: 3px;
            background: var(--sefar-accent);
            content: '';
        }

        .client-export-summary:focus-visible,
        .client-exports .sefar-button:focus-visible,
        .client-export-reset:focus-visible {
            outline: 2px solid var(--sefar-accent);
            outline-offset: 3px;
        }

        .client-export-summary .card-body {
            display: flex;
            flex-direction: column;
            gap: 0.4rem;
            padding: 1.15rem 1.25rem;
        }

        .client-export-summary-top {
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 0.75rem;
        }

        .client-export-count {
            color: var(--sefar-text);
            font-size: 1.8rem;
            line-height: 1.2;
        }

        .client-export-summary-top > i {
            color: var(--sefar-accent);
        }

        .client-export-summary-label {
            font-weight: 700;
        }

        .client-export-note {
            color: var(--sefar-muted);
            font-size: 0.875rem;
            line-height: 1.55;
        }

        .client-export-form,
        .client-export-downloads {
            display: flex;
            flex-wrap: wrap;
            gap: 1rem;
        }

        .client-export-form {
            align-items: flex-end;
        }

        .client-export-field {
            flex: 1 1 18rem;
            min-width: 0;
        }

        .client-exports .form-control {
            height: 3rem;
            font-size: 1rem;
        }

        .client-exports .sefar-button {
            min-height: 3rem;
            padding: 0.75rem 1.25rem;
            font-size: 1rem;
            font-weight: 500;
        }

        .client-export-reset {
            display: inline-flex;
            align-items: center;
            min-height: 3rem;
            color: var(--sefar-text);
            text-decoration: underline;
        }

        .client-export-downloads {
            align-items: center;
            justify-content: space-between;
            margin-top: 1.5rem;
            padding-top: 1.25rem;
            border-top: 1px solid var(--sefar-border);
        }

        .client-export-result {
            flex: 1 1 20rem;
            min-width: 0;
        }

        .client-exports .table td {
            vertical-align: middle;
        }

        .client-exports .pagination {
            flex-wrap: wrap;
            gap: 0.25rem;
            margin: 0;
        }

        .client-exports .page-link {
            min-width: 2.75rem;
            min-height: 2.75rem;
        }
    </style>
@stop
