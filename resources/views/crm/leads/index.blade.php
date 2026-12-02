@extends('adminlte::page')

@section('title', 'Leads')
@section('css')
    <link rel="stylesheet" href="{{ asset('css/crm-leads.css') }}?v={{ filemtime(public_path('css/crm-leads.css')) }}">
@stop

@section('content_header')
    <div class="d-flex flex-wrap justify-content-between align-items-center">
        <h1 class="mb-2">Leads</h1>
        <a href="{{ route('crm.leads.create') }}" class="btn btn-primary mb-2"><i class="fas fa-plus mr-1" aria-hidden="true"></i>Nuevo lead</a>
    </div>
@stop

@section('content')
<div class="crm-lead-workspace">
    @if(session('success'))<div class="alert alert-success">{{ session('success') }}</div>@endif
    @if($errors->any())<div class="alert alert-danger">{{ $errors->first() }}</div>@endif
    <nav class="lead-toolbar mb-3" aria-label="Responsables de leads">
        <a href="{{ route('crm.leads.index', array_merge($filters, ['responsable' => ''])) }}" class="btn {{ empty($filters['responsable']) ? 'btn-primary' : 'btn-outline-primary' }}">Todos los leads</a>
        <a href="{{ route('crm.leads.index', array_merge($filters, ['responsable' => 'mine'])) }}" class="btn {{ ($filters['responsable'] ?? '') === 'mine' ? 'btn-primary' : 'btn-outline-primary' }}">Mis leads</a>
        <a href="{{ route('crm.leads.index', array_merge($filters, ['responsable' => 'unassigned'])) }}" class="btn {{ ($filters['responsable'] ?? '') === 'unassigned' ? 'btn-primary' : 'btn-outline-primary' }}">Sin asignar</a>
    </nav>
    <div class="card">
        <div class="card-body">
            <form method="GET" action="{{ route('crm.leads.index') }}" data-lead-filters data-timezone="{{ $timezone }}">
                <input type="hidden" name="timezone" value="{{ $timezone }}" data-kalendia-timezone-input>
                <div class="form-row">
                    <div class="form-group col-md-6 col-xl-4">
                        <label for="lead-search">Buscar</label>
                        <input id="lead-search" name="q" value="{{ $search }}" class="form-control" placeholder="Nombre, correo, teléfono o pasaporte" maxlength="255">
                    </div>
                    <div class="form-group col-md-6 col-xl-4">
                        <label for="lead-follow-up">Seguimiento</label>
                        <select id="lead-follow-up" name="seguimiento" class="form-control">
                            <option value="">Todos</option>
                            @foreach(['overdue' => 'Vencidos', 'today' => 'Hoy', 'upcoming' => 'Próximos', 'none' => 'Sin seguimiento pendiente'] as $key => $label)
                                <option value="{{ $key }}" @selected(($filters['seguimiento'] ?? '') === $key)>{{ $label }}</option>
                            @endforeach
                        </select>
                    </div>
                    <div class="form-group col-md-6 col-xl-4">
                        <label for="lead-assignee">Responsable</label>
                        <select id="lead-assignee" name="responsable" class="form-control">
                            <option value="">Todos</option>
                            <option value="mine" @selected(($filters['responsable'] ?? '') === 'mine')>Asignados a mí</option>
                            <option value="unassigned" @selected(($filters['responsable'] ?? '') === 'unassigned')>Sin asignar</option>
                            @foreach($internalUsers as $internal)
                                <option value="{{ $internal->id }}" @selected((string) ($filters['responsable'] ?? '') === (string) $internal->id)>{{ $internal->name }}</option>
                            @endforeach
                        </select>
                    </div>
                    <div class="form-group col-md-4">
                        <label for="lead-stage">Etapa</label>
                        <select id="lead-stage" name="etapa" class="form-control"><option value="">Todas</option>@foreach($stages as $key => $label)<option value="{{ $key }}" @selected($etapa === $key)>{{ $label }}</option>@endforeach</select>
                    </div>
                    <div class="form-group col-md-4">
                        <label for="lead-status">Estado</label>
                        <select id="lead-status" name="estado" class="form-control"><option value="">Todos</option>@foreach(['abierto' => 'Abierto', 'convertido' => 'Convertido', 'perdido' => 'Perdido'] as $key => $label)<option value="{{ $key }}" @selected($estado === $key)>{{ $label }}</option>@endforeach</select>
                    </div>
                    <div class="form-group col-md-4">
                        <label for="lead-source">Origen</label>
                        <input id="lead-source" name="origen" value="{{ $filters['origen'] ?? '' }}" class="form-control" maxlength="120" placeholder="Nombre del origen">
                    </div>
                </div>
                <div class="lead-toolbar">
                    <button class="btn btn-primary">Aplicar filtros</button>
                    <a href="{{ route('crm.leads.index') }}" class="btn btn-outline-secondary">Limpiar</a>
                </div>
            </form>
            <details class="mt-3">
                <summary class="small text-muted">Zona horaria de los seguimientos</summary>
                <div class="pt-3">@include('kalendia.partials.timezone', ['timezoneContextHelp' => 'El filtro Hoy usa el día de esta zona horaria.'])</div>
            </details>
        </div>
    </div>
    <div class="card">
        <div class="card-header d-flex align-items-center"><span>{{ number_format($leads->total(), 0, ',', '.') }} leads</span><span class="small text-muted ml-auto">Primero, el seguimiento pendiente más antiguo</span></div>
        <div class="table-responsive">
            <table class="table table-hover mb-0">
                <thead><tr><th scope="col">Contacto</th><th scope="col">Etapa y origen</th><th scope="col">Responsable</th><th scope="col">Última actividad</th><th scope="col">Próximo seguimiento</th><th scope="col">Acciones</th></tr></thead>
                <tbody>
                @forelse($leads as $lead)
                    <tr>
                        <td><a href="{{ route('crm.leads.show', $lead) }}" class="font-weight-bold">{{ $lead->nombre }}</a><small class="d-block text-muted">{{ $lead->email ?: 'Sin correo' }}</small><small class="d-block text-muted">{{ $lead->telefono ?: 'Sin teléfono' }}</small></td>
                        <td>{{ $stages[$lead->etapa] ?? $lead->etapa }}<small class="d-block text-muted">{{ $lead->origen ?: 'Sin origen registrado' }} · {{ ucfirst($lead->estado) }}</small></td>
                        <td>{{ $lead->assignee?->name ?: 'Sin asignar' }}</td>
                        <td>@include('crm.partials.local-time', ['date' => $lead->last_activity_at])</td>
                        <td>
                            @if($lead->next_follow_up_at)
                                <span class="badge badge-{{ $lead->next_follow_up_at->isPast() ? 'warning' : 'info' }}">{{ $lead->next_follow_up_at->isPast() ? 'Vencido' : 'Pendiente' }}</span>
                                <span class="d-block">@include('crm.partials.local-time', ['date' => $lead->next_follow_up_at])</span>
                            @else<span class="text-muted">Sin seguimiento pendiente</span>@endif
                        </td>
                        <td><div class="lead-toolbar">
                            <a href="{{ route('crm.leads.show', $lead) }}" class="btn btn-sm btn-outline-primary">Ver ficha</a>
                            <a href="{{ route('crm.activities.create', ['lead_id' => $lead->id]) }}" class="btn btn-sm btn-outline-secondary" aria-label="Registrar actividad de {{ $lead->nombre }}" title="Registrar actividad"><i class="fas fa-history" aria-hidden="true"></i></a>
                        </div></td>
                    </tr>
                @empty
                    <tr><td colspan="6" class="text-center text-muted py-4">No hay leads para estos filtros.</td></tr>
                @endforelse
                </tbody>
            </table>
        </div>
        @if($leads->hasPages())<div class="card-footer">{{ $leads->links() }}</div>@endif
    </div>
</div>
@stop

@section('js')
    <script src="{{ asset('js/crm-leads.js') }}" defer></script>
@stop
