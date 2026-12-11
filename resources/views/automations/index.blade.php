@extends('adminlte::page')

@section('title', 'Automatizaciones')

@section('content_header')
    <div class="d-flex flex-wrap justify-content-between align-items-center">
        <div>
            <h1 class="mb-1"><i class="fas fa-bolt mr-2" style="color:#d9a441"></i>Automatizaciones</h1>
            <p class="text-muted mb-0">Flujos que conectan eventos de clientes con acciones de tu equipo.</p>
        </div>
        <div class="mt-2 mt-md-0">
            <a href="{{ route('admin.automation-webhooks.index') }}" class="btn btn-outline-secondary">Fuentes webhook</a>
            <form action="{{ route('automations.run-due') }}" method="POST" class="d-inline">@csrf
                <button class="btn btn-outline-primary"><i class="fas fa-play mr-1"></i>Procesar pendientes</button>
            </form>
            <a href="{{ route('automations.create') }}" class="btn btn-primary ml-1"><i class="fas fa-plus mr-1"></i>Nuevo flujo</a>
        </div>
    </div>
@stop

@section('content')
    <style>
        .automation-overview { --flow-blue:#174a7e; --flow-gold:#d9a441; }
        .automation-overview .flow-stat { border:1px solid #e3eaf1; border-top:3px solid var(--flow-blue); border-radius:.5rem; background:#fff; padding:1rem 1.15rem; height:100%; }
        .automation-overview .flow-stat.gold { border-top-color:var(--flow-gold); }
        .automation-overview .flow-stat-label { color:#64748b; font-size:.78rem; text-transform:uppercase; letter-spacing:.06em; }
        .automation-overview .flow-stat-value { color:#173a5e; font-size:1.65rem; font-weight:700; line-height:1.2; }
        .automation-overview .flow-card { border:1px solid #e1e8ef; border-radius:.65rem; background:#fff; box-shadow:0 2px 8px rgba(24,58,91,.045); overflow:hidden; }
        .automation-overview .flow-card-head { display:flex; justify-content:space-between; align-items:flex-start; gap:1rem; padding:1.1rem 1.25rem .8rem; }
        .automation-overview .flow-name { color:#173a5e; font-size:1.08rem; font-weight:700; margin:0; }
        .automation-overview .flow-map { display:grid; grid-template-columns:minmax(0,1fr) 36px minmax(0,1fr) 36px minmax(0,1.2fr); align-items:stretch; gap:.45rem; padding:.25rem 1.25rem 1.2rem; }
        .automation-overview .flow-node { min-width:0; border:1px solid #e4ebf2; border-radius:.5rem; background:#f8fafc; padding:.8rem .9rem; }
        .automation-overview .flow-node.trigger { border-left:3px solid var(--flow-blue); }
        .automation-overview .flow-node.conditions { border-left:3px solid var(--flow-gold); }
        .automation-overview .flow-node.actions { border-left:3px solid #43a17b; }
        .automation-overview .flow-node-label { display:block; color:#718096; font-size:.69rem; font-weight:700; letter-spacing:.07em; text-transform:uppercase; margin-bottom:.35rem; }
        .automation-overview .flow-node-title { color:#26394d; font-weight:600; }
        .automation-overview .flow-node small { display:block; margin-top:.25rem; overflow-wrap:anywhere; }
        .automation-overview .flow-arrow { color:#9aabba; display:flex; align-items:center; justify-content:center; }
        .automation-overview .flow-foot { display:flex; justify-content:space-between; align-items:center; gap:1rem; border-top:1px solid #edf1f5; padding:.8rem 1.25rem; }
        .automation-overview .flow-actions-list { list-style:none; margin:0; padding:0; }
        .automation-overview .flow-actions-list li + li { margin-top:.35rem; }
        .automation-overview .flow-empty { border:1px dashed #cbd8e4; background:#f8fafc; border-radius:.65rem; padding:2rem 1rem; text-align:center; }
        .automation-overview .run-row { border-bottom:1px solid #edf1f5; padding:.8rem 1rem; }
        .automation-overview .run-row:last-child { border-bottom:0; }
        @media (max-width:767.98px) {
            .automation-overview .flow-map { grid-template-columns:1fr; }
            .automation-overview .flow-arrow { transform:rotate(90deg); min-height:20px; }
            .automation-overview .flow-foot { align-items:flex-start; flex-direction:column; }
        }
    </style>

    <div class="automation-overview">
        @if(session('success')) <div class="alert alert-success">{{ session('success') }}</div> @endif

        <div class="row mb-3">
            <div class="col-6 col-lg-3 mb-2"><div class="flow-stat"><div class="flow-stat-label">Todos los flujos</div><div class="flow-stat-value">{{ $totals['all'] }}</div></div></div>
            <div class="col-6 col-lg-3 mb-2"><div class="flow-stat gold"><div class="flow-stat-label">Activos</div><div class="flow-stat-value">{{ $totals['active'] }}</div></div></div>
            <div class="col-6 col-lg-3 mb-2"><div class="flow-stat"><div class="flow-stat-label">En pausa</div><div class="flow-stat-value">{{ $totals['paused'] }}</div></div></div>
            <div class="col-6 col-lg-3 mb-2"><div class="flow-stat gold"><div class="flow-stat-label">Mostrando</div><div class="flow-stat-value">{{ $rules->total() }}</div></div></div>
        </div>

        <div class="card card-outline card-primary">
            <div class="card-header d-flex flex-wrap align-items-center justify-content-between">
                <h3 class="card-title mb-2 mb-md-0">Flujos de trabajo</h3>
                <form method="GET" action="{{ route('automations.index') }}" class="form-inline">
                    <input type="hidden" name="state" value="{{ $filters['state'] ?? 'all' }}">
                    <label for="automation-search" class="sr-only">Buscar flujo</label>
                    <div class="input-group input-group-sm">
                        <input id="automation-search" type="search" name="q" value="{{ $filters['q'] ?? '' }}" class="form-control" placeholder="Buscar por nombre">
                        <div class="input-group-append"><button class="btn btn-outline-primary" aria-label="Buscar"><i class="fas fa-search"></i></button></div>
                    </div>
                    @if(!empty($filters['q'])) <a class="btn btn-sm btn-link" href="{{ route('automations.index', ['state'=>$filters['state'] ?? 'all']) }}">Limpiar</a> @endif
                </form>
            </div>
            <div class="card-body pb-2">
                <nav class="nav nav-pills mb-3" aria-label="Filtrar flujos por estado">
                    @foreach(['all'=>'Todos','active'=>'Activos','paused'=>'En pausa'] as $state => $label)
                        <a class="nav-link py-1 px-3 mr-1 {{ ($filters['state'] ?? 'all') === $state ? 'active' : '' }}" href="{{ route('automations.index', array_filter(['state'=>$state,'q'=>$filters['q'] ?? null])) }}">{{ $label }}</a>
                    @endforeach
                </nav>

                @forelse($rules as $rule)
                    @php
                        $conditions = is_array($rule->conditions) ? $rule->conditions : [];
                        $conditions = $conditions['all'] ?? $conditions;
                        $conditionCount = count($conditions);
                    @endphp
                    <article class="flow-card mb-3">
                        <div class="flow-card-head">
                            <div>
                                <h4 class="flow-name">{{ $rule->name }}</h4>
                                @if($rule->description)<p class="text-muted small mb-0 mt-1">{{ $rule->description }}</p>@endif
                            </div>
                            <span class="badge badge-{{ $rule->is_active ? 'success' : 'secondary' }}">{{ $rule->is_active ? 'Activo' : 'En pausa' }}</span>
                        </div>
                        <div class="flow-map">
                            <div class="flow-node trigger"><span class="flow-node-label">Cuando</span><span class="flow-node-title">{{ \App\Support\AutomationFlowCatalog::triggerLabel($rule) }}</span><small class="text-muted">{{ $rule->trigger_type === 'schedule' ? 'Horario configurado · '.$rule->timezone : ($rule->trigger_type === 'date_field' ? 'Según la fecha del representado' : 'Se inicia al recibir el evento') }}</small></div>
                            <div class="flow-arrow" aria-hidden="true"><i class="fas fa-long-arrow-alt-right"></i></div>
                            <div class="flow-node conditions"><span class="flow-node-label">Si se cumple</span><span class="flow-node-title">{{ $conditionCount ? $conditionCount.' '.\Illuminate\Support\Str::plural('condición', $conditionCount) : 'Sin filtros adicionales' }}</span>
                                @if($conditionCount)<small class="text-muted">Deben cumplirse todas para continuar</small>@else<small class="text-muted">Se ejecuta con cada disparador válido</small>@endif
                            </div>
                            <div class="flow-arrow" aria-hidden="true"><i class="fas fa-long-arrow-alt-right"></i></div>
                            <div class="flow-node actions"><span class="flow-node-label">Entonces</span>
                                @if($rule->actions->isNotEmpty())
                                    <ul class="flow-actions-list">@foreach($rule->actions as $action)<li><span class="flow-node-title">{{ \App\Support\AutomationFlowCatalog::actionLabel($action->action_type) }}</span>@if($action->delay_minutes)<small class="text-muted">{{ $action->delay_minutes }} min después</small>@endif</li>@endforeach</ul>
                                @else <span class="flow-node-title text-muted">Sin acciones activas</span> @endif
                            </div>
                        </div>
                        <div class="flow-foot">
                            <small class="text-muted"><i class="fas fa-chart-line mr-1"></i>{{ $rule->runs_count }} {{ ($rule->runs_count === 1 ? 'ejecución' : 'ejecuciones') }} · {{ $rule->actions_count }} {{ ($rule->actions_count === 1 ? 'acción activa' : 'acciones activas') }}</small>
                            <div class="d-flex align-items-center">
                                <a href="{{ route('automations.edit', $rule) }}" class="btn btn-sm btn-primary"><i class="fas fa-eye mr-1"></i>Abrir flujo</a>
                                <form action="{{ route('automations.toggle', $rule) }}" method="POST" class="ml-2">@csrf @method('PATCH')
                                    <button class="btn btn-sm btn-outline-secondary">{{ $rule->is_active ? 'Pausar' : 'Activar' }}</button>
                                </form>
                            </div>
                        </div>
                    </article>
                @empty
                    <div class="flow-empty">
                        <i class="fas fa-project-diagram fa-2x mb-3" style="color:#174a7e"></i>
                        <h4 class="h5">{{ ($filters['q'] ?? '') ? 'No encontramos flujos con esa búsqueda' : 'Aún no hay flujos configurados' }}</h4>
                        <p class="text-muted mb-3">Empieza con una plantilla y adapta el disparador y las acciones a tu proceso.</p>
                        <a href="{{ route('automations.create', ['preset'=>'stage-followup']) }}" class="btn btn-outline-primary mr-1 mb-1">Seguimiento al cambiar de etapa</a>
                        <a href="{{ route('automations.create', ['preset'=>'date-reminder']) }}" class="btn btn-outline-secondary mb-1">Recordatorio por fecha</a>
                    </div>
                @endforelse
            </div>
            @if($rules->hasPages())<div class="card-footer">{{ $rules->links() }}</div>@endif
        </div>

        <div class="card card-outline card-secondary">
            <div class="card-header"><h3 class="card-title">Ejecuciones recientes</h3></div>
            <div class="card-body p-0">
                @forelse($recentRuns as $run)
                    <details class="run-row">
                        <summary class="d-flex flex-wrap align-items-center justify-content-between">
                            <span><strong>{{ $run->rule?->name ?: 'Flujo eliminado' }}</strong><small class="text-muted ml-2">{{ optional($run->created_at)->format('d/m/Y H:i') }}</small></span>
                            <span class="d-flex align-items-center"><span class="badge badge-{{ $run->status === 'completed' ? 'success' : ($run->status === 'failed' ? 'danger' : 'secondary') }} mr-2">{{ ['pending'=>'Pendiente','running'=>'En curso','completed'=>'Completada','failed'=>'Fallida','skipped'=>'Omitida','cancelled'=>'Cancelada'][$run->status] ?? $run->status }}</span><small class="text-muted">Ver detalle</small></span>
                        </summary>
                        <div class="small text-muted pt-2 pl-2">
                            <div>Acción: {{ $run->action?->action_type ? \App\Support\AutomationFlowCatalog::actionLabel($run->action->action_type) : '—' }} · Representado: {{ $run->entity_id ?: '—' }}</div>
                            @if($run->error_message || data_get($run->result, 'reason'))<div class="mt-1">{{ $run->error_message ?: data_get($run->result, 'reason') }}</div>@endif
                        </div>
                    </details>
                @empty
                    <p class="text-muted text-center py-3 mb-0">Sin ejecuciones todavía.</p>
                @endforelse
            </div>
        </div>
    </div>
@stop
