@extends('adminlte::page')

@section('title', $lead->nombre.' · Lead')
@section('css')
    <link rel="stylesheet" href="{{ asset('css/crm-leads.css') }}?v={{ filemtime(public_path('css/crm-leads.css')) }}">
@stop

@section('content_header')
    <div class="d-flex flex-wrap justify-content-between align-items-start">
        <div class="mb-2"><p class="text-muted mb-1">Lead · {{ \App\Models\Lead::STAGES[$lead->etapa] ?? $lead->etapa }}</p><h1 class="mb-1">{{ $lead->nombre }}</h1></div>
        <a href="{{ route('crm.leads.index') }}" class="btn btn-outline-secondary mb-2"><i class="fas fa-arrow-left mr-1" aria-hidden="true"></i>Volver a leads</a>
    </div>
@stop

@section('content')
<div class="crm-lead-workspace">
    @if(session('success'))<div class="alert alert-success">{{ session('success') }}</div>@endif
    <div class="lead-toolbar mb-3">
        <a href="{{ route('crm.activities.create', ['lead_id' => $lead->id]) }}" class="btn btn-primary"><i class="fas fa-plus mr-1" aria-hidden="true"></i>Registrar actividad</a>
        <a href="{{ route('crm.quotes.create', ['lead_id' => $lead->id]) }}" class="btn btn-outline-primary">Crear presupuesto</a>
        <a href="{{ route('crm.leads.edit', $lead) }}" class="btn btn-outline-secondary">Editar lead</a>
    </div>

    <div class="lead-overview">
        <section class="card" aria-labelledby="lead-contact-title">
            <div class="card-header"><h2 id="lead-contact-title" class="h5 mb-0">Contacto</h2></div>
            <div class="card-body"><dl class="lead-facts">
                <div><dt>Correo</dt><dd>@if($lead->email)<a href="mailto:{{ $lead->email }}">{{ $lead->email }}</a>@else Sin correo @endif</dd></div>
                <div><dt>Teléfono</dt><dd>{{ $lead->telefono ?: 'Sin teléfono' }}</dd></div>
                <div><dt>Responsable</dt><dd>{{ $lead->assignee?->name ?: 'Sin asignar' }}</dd></div>
                <div><dt>Origen</dt><dd>{{ $lead->origen ?: 'Sin origen registrado' }}</dd></div>
                <div><dt>Estado</dt><dd>{{ ucfirst($lead->estado) }}</dd></div>
                <div><dt>Identificación</dt><dd>{{ $lead->passport ?: 'Sin registrar' }}</dd></div>
            </dl>
            @if($lead->convertedUser)
                <p class="mt-3 mb-0">Representado asociado
                    @can('crud.users.index')<a href="{{ route('crud.users.edit', $lead->convertedUser) }}">{{ $lead->convertedUser->name }}</a>
                    @else {{ $lead->convertedUser->name }} @endcan
                </p>
            @endif
            </div>
        </section>
        <section class="card" aria-labelledby="lead-next-title">
            <div class="card-header"><h2 id="lead-next-title" class="h5 mb-0">Próximo seguimiento</h2></div>
            <div class="card-body">
                @if($nextFollowUp)
                    <div class="lead-follow-up">
                        <span class="badge badge-{{ $nextFollowUp->follow_up_at->isPast() ? 'warning' : 'info' }} mb-2">{{ $nextFollowUp->follow_up_at->isPast() ? 'Vencido' : 'Pendiente' }}</span>
                        <h3 class="h6">{{ $nextFollowUp->subject }}</h3>
                        <p>@include('crm.partials.local-time', ['date' => $nextFollowUp->follow_up_at])</p>
                        <form method="POST" action="{{ route('crm.activities.follow-up.complete', $nextFollowUp) }}">@csrf @method('PATCH')<input type="hidden" name="follow_up_at" value="{{ $nextFollowUp->follow_up_at->toIso8601String() }}"><button class="btn btn-sm btn-primary">Marcar seguimiento completado</button></form>
                    </div>
                @else
                    <p class="text-muted">Sin seguimiento pendiente.</p>
                    <a href="{{ route('crm.activities.create', ['lead_id' => $lead->id]) }}" class="btn btn-outline-primary">Programar seguimiento</a>
                @endif
            </div>
        </section>
    </div>

    <details class="mb-3"><summary class="small text-muted">Zona horaria de las actividades</summary><div class="pt-3">@include('kalendia.partials.timezone', ['timezoneContextHelp' => 'Las actividades se muestran en la zona seleccionada.'])</div></details>

    <section class="card" aria-labelledby="lead-forms-title">
        <div class="card-header"><h2 id="lead-forms-title" class="h5 mb-0">Formularios recibidos</h2></div>
        <div class="card-body">@include('crm.capture.partials.contact-responses',['events'=>$captureEvents??collect()])</div>
        @if(($captureEvents??null) instanceof \Illuminate\Contracts\Pagination\Paginator && $captureEvents->hasPages())<div class="card-footer">{{ $captureEvents->links() }}</div>@endif
    </section>

    <section class="card" aria-labelledby="lead-history-title">
        <div class="card-header d-flex align-items-center"><h2 id="lead-history-title" class="h5 mb-0">Actividades</h2><span class="small text-muted ml-auto">{{ $activities->total() }} registradas</span></div>
        <div class="card-body">
            <ol class="lead-activity-list">
                @forelse($activities as $activity)
                    <li>
                        <div class="d-flex flex-wrap align-items-start justify-content-between">
                            <div><span class="small text-muted">{{ $activityTypes[$activity->type] ?? 'Actividad' }} · @include('crm.partials.local-time', ['date' => $activity->occurred_at])</span><h3 class="h6 mt-1 mb-1">{{ $activity->subject }}</h3><small class="text-muted">{{ $activity->createdBy?->name ?: 'Usuario no disponible' }}</small></div>
                            <a href="{{ route('crm.activities.edit', $activity) }}" class="btn btn-sm btn-outline-secondary">Editar actividad</a>
                        </div>
                        @if($activity->details)<p class="lead-activity-details">{{ $activity->details }}</p>@endif
                        @if($activity->follow_up_at)
                            <div class="lead-toolbar mt-2">
                                <span class="small">Seguimiento @include('crm.partials.local-time', ['date' => $activity->follow_up_at])</span>
                                @if($activity->follow_up_completed_at)
                                    <span class="badge badge-success">Completado</span>
                                @else
                                    <form method="POST" action="{{ route('crm.activities.follow-up.complete', $activity) }}">@csrf @method('PATCH')<input type="hidden" name="follow_up_at" value="{{ $activity->follow_up_at->toIso8601String() }}"><button class="btn btn-sm btn-outline-primary">Completar seguimiento</button></form>
                                @endif
                            </div>
                        @endif
                    </li>
                @empty<li class="text-muted">Todavía no hay actividades registradas para este lead.</li>@endforelse
            </ol>
        </div>
        @if($activities->hasPages())<div class="card-footer">{{ $activities->links() }}</div>@endif
    </section>

    <section class="card" aria-labelledby="lead-quotes-title">
        <div class="card-header d-flex align-items-center"><h2 id="lead-quotes-title" class="h5 mb-0">Presupuestos</h2><span class="small text-muted ml-auto">{{ $quotes->total() }} registrados</span></div>
        <div class="table-responsive"><table class="table table-hover mb-0">
            <thead><tr><th scope="col">Presupuesto</th><th scope="col">Estado</th><th scope="col">Vigencia</th><th scope="col">Importe</th><th scope="col">Acción</th></tr></thead>
            <tbody>
                @forelse($quotes as $quote)
                    <tr><td><strong>{{ $quote->quote_number }}</strong><small class="d-block text-muted">{{ $quote->title }}</small></td><td>{{ $quoteStatuses[$quote->status] ?? $quote->status }}</td><td>{{ $quote->valid_until?->format('d/m/Y') ?: 'Sin fecha' }}</td><td class="text-nowrap">{{ format_money((float) $quote->total, 2, ',', '.') }} {{ $quote->currency }}</td><td><a href="{{ route('crm.quotes.show', $quote) }}" class="btn btn-sm btn-outline-primary">Ver presupuesto</a></td></tr>
                @empty<tr><td colspan="5" class="text-muted py-3">Todavía no hay presupuestos para este lead.</td></tr>@endforelse
            </tbody>
        </table></div>
        @if($quotes->hasPages())<div class="card-footer">{{ $quotes->links() }}</div>@endif
    </section>
</div>
@stop
