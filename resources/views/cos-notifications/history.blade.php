@extends('adminlte::page')
@section('title', 'Historial de avisos del COS')
@section('content_header')
<div class="d-flex flex-wrap justify-content-between align-items-center">
    <div><h1>Historial de avisos del COS</h1><p class="text-muted mb-0">Cambios de estatus recibidos desde HubSpot y Monday.</p></div>
    <a href="{{ route('cos-notifications.templates.index') }}" class="btn btn-outline-primary">Configurar plantillas</a>
</div>
@stop
@section('content')
@if(!$ready)<div class="alert alert-info">Aplica las migraciones de avisos del COS para habilitar el historial.</div>@else
@php($labels = ['pending'=>'En cola','sending'=>'Enviando','sent'=>'Aceptado por el correo','suppressed'=>'Envío omitido','superseded'=>'Reemplazado por otro estatus','uncertain'=>'Entrega por revisar','failed'=>'Preparación fallida'])
<div class="card"><div class="card-body">
    <form method="get" class="row align-items-end">
        <div class="col-md-4 form-group"><label for="status">Estado del aviso</label><select id="status" name="status" class="form-control"><option value="">Todos</option>@foreach($labels as $key=>$label)<option value="{{ $key }}" @selected(request('status') === $key)>{{ $label }}</option>@endforeach</select></div>
        <div class="col-md-4 form-group"><label for="user_id">ID del representado</label><input id="user_id" type="number" min="1" name="user_id" class="form-control" value="{{ request('user_id') }}"></div>
        <div class="col-md-4 form-group"><button class="btn btn-primary">Filtrar</button></div>
    </form>
    <p class="small text-muted mb-0">La aceptación del correo no confirma su lectura. Una entrega por revisar conserva sus referencias y evita un reenvío automático que pueda duplicarla.</p>
</div></div>
<div class="card"><div class="table-responsive"><table class="table table-hover mb-0">
    <thead><tr><th>Detectado</th><th>Representado</th><th>Proceso</th><th>Cambio</th><th>Origen</th><th>Correo</th></tr></thead><tbody>
    @forelse($notifications as $notification)
    <tr>
        <td>{{ $notification->created_at->format('d/m/Y H:i') }}</td>
        <td>@if($notification->user)<a href="{{ route('crud.users.edit', $notification->user) }}">{{ trim($notification->user->nombres.' '.$notification->user->apellidos) ?: $notification->user->name }}</a>@else Representado eliminado @endif <small class="d-block text-muted">ID {{ $notification->user_id }}</small></td>
        <td>{{ $notification->current_status['process_name'] ?? '' }}</td>
        <td><small class="d-block text-muted">{{ $notification->previous_status['status_name'] ?? 'Sin estatus previo' }}</small>{{ $notification->current_status['status_name'] ?? '' }}</td>
        <td>{{ $notification->source === 'hubspot' ? 'HubSpot' : 'Monday' }}</td>
        <td><strong>{{ $labels[$notification->status] ?? $notification->status }}</strong>@if($notification->mailLog)<small class="d-block text-muted">Correo #{{ $notification->app_mail_log_id }} · {{ \App\Models\AppMailLog::STATUSES[$notification->mailLog->status] ?? $notification->mailLog->status }}</small>@endif<small class="d-block text-muted">{{ $notification->recipient }}</small></td>
    </tr>
    @empty<tr><td colspan="6" class="text-center text-muted p-4">Todavía no hay cambios de estatus notificados.</td></tr>@endforelse
    </tbody></table></div><div class="card-footer">{{ $notifications->links() }}</div></div>
@endif
@stop
