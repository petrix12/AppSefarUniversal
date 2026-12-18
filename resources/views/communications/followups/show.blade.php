@extends('adminlte::page')
@section('title','Seguimiento interno')
@section('content_header')<a href="{{ route('communications.followups.index') }}">← Avisos y tareas</a><h1>{{ $followup->context['title'] }}</h1><p class="text-muted">{{ $followup->context['contact_name']??$followup->client?->name??$followup->lead?->nombre }} · {{ $followup->context['description'] }}</p>@stop
@section('content')
@php $task=$followup->relationLoaded('task')?$followup->task:null; @endphp
<div class="card"><div class="card-body"><h2 class="h5">Responsable y tarea</h2><p>Asesor: <strong>{{ $followup->owner?->name ?: 'Pendiente de asignación' }}</strong></p>
@if($task)<p>Tarea <strong>#{{ $task->id }} · {{ $task->title }}</strong><br>Estado: {{ ['pending'=>'Pendiente','in_progress'=>'En curso','completed'=>'Completada','canceled'=>'Cancelada'][$task->status]??$task->status }} · Atender antes del {{ $task->due_date?->format('d/m/Y') }}</p>@can('tasks.view')@if($task->user_id==auth()->id())<a href="{{ url('/tasks').'?status=all&q='.urlencode('[crm_followup:'.$followup->id.']') }}" class="btn btn-sm btn-primary mb-2">Abrir mi tarea</a>@endif @endcan @else<p class="text-muted">{{ $followup->prepared_at?'No se pudo crear la tarea. Revisa la asignación del contacto y la disponibilidad del módulo de tareas.':'La tarea y los avisos están pendientes de procesar.' }}</p>@endif
@if($followup->client && (app(\App\Services\CommunicationAccess::class)->administrator(auth()->user()) || $followup->client->owner_id==auth()->id()))@can('crud.users.index')<a class="btn btn-outline-primary btn-sm" href="{{ route('crud.users.edit',$followup->client) }}#client-communications-panel">Abrir ficha del representado</a>@endcan @endif
@if($task && $isAdministrator)<a href="{{ route('tasks.admin.index',['q'=>'[crm_followup:'.$followup->id.']']) }}" class="btn btn-outline-primary btn-sm">Revisar tarea en Administración</a>@endif
@if($source && $followup->source_type==='email' && ($isAdministrator || app(\App\Services\CrmFollowupService::class)->currentOwner($followup)?->id===auth()->id()))<a class="btn btn-outline-primary btn-sm" href="{{ route('communications.index',['thread'=>$source->thread_id]) }}">Responder en Comunicaciones</a>@endif
</div></div>
<div class="card"><div class="card-header"><h2 class="h5 mb-0">Registro de avisos a los interesados</h2></div><div class="card-body"><p class="text-muted small">El aviso interno se registra en las notificaciones de cada cuenta. «Leída en la app» acredita que se marcó como leída; no equivale a completar la tarea. La entrega por correo depende de la confirmación del proveedor.</p></div>
<div class="table-responsive"><table class="table mb-0"><thead><tr><th>Destinatario</th><th>Función</th><th>Notificación interna</th><th>Correo</th></tr></thead><tbody>
@forelse($followup->recipients as $recipient)
@php
    $notice=$recipient->relationLoaded('notification')?$recipient->notification:null;
    $log=$recipient->relationLoaded('mailLog')?$recipient->mailLog:null;
    $mailState=match(true) {$log?->status==='delivered'=>'Entregado al servidor de destino',$log?->status==='bounced'=>'Rebote',$log?->status==='complained'=>'Queja de correo',default=>['pending'=>'Pendiente','sending'=>'Enviando','sent'=>'Aceptado por el proveedor','uncertain'=>'Por comprobar','suppressed'=>'Correo suspendido u omitido','cancelled'=>'Destinatario no disponible','disabled'=>'Solo aviso interno'][$recipient->email_status]??$recipient->email_status};
@endphp
<tr><td><strong>{{ $recipient->user?->name ?: $recipient->email }}</strong>@if($recipient->user)<small class="d-block text-muted">{{ $recipient->email }}</small>@endif</td><td>{{ $recipient->is_owner?'Asesor asignado':($recipient->email===\App\Services\CrmFollowupPolicy::INFO?'Atención general':'Interesado') }}</td><td>{{ $notice?->read_at?'Leída en la app':($recipient->app_notified_at?'Aviso registrado':($recipient->user_id?'Pendiente':'Sin cuenta interna identificada')) }}@if($recipient->app_notified_at)<small class="d-block text-muted">{{ $recipient->app_notified_at->timezone('America/Caracas')->format('d/m/Y H:i') }}</small>@endif</td><td>{{ $mailState }}@if($recipient->email_sent_at)<small class="d-block text-muted">{{ $recipient->email_sent_at->timezone('America/Caracas')->format('d/m/Y H:i') }}</small>@endif</td></tr>
@empty<tr><td colspan="4" class="text-muted">Los destinatarios están pendientes de preparar.</td></tr>@endforelse
</tbody></table></div></div>
<div class="card"><div class="card-header"><h2 class="h5 mb-0">Comunicación que requiere seguimiento</h2></div><div class="card-body">
@if(!$source)<p class="text-muted">El contenido original ya no está disponible.</p>
@elseif($followup->source_type==='form')<dl>@foreach($source->data as $key=>$value)<dt>{{ collect($source->field_snapshot??[])->firstWhere('key',$key)['label']??$key }}</dt><dd style="white-space:pre-wrap;overflow-wrap:anywhere">{{ is_scalar($value)?$value:json_encode($value,JSON_UNESCAPED_UNICODE) }}</dd>@endforeach</dl>
@elseif($followup->source_type==='email')@if($source->status==='deleted')<p>Este mensaje fue eliminado.</p>@else<h3 class="h6">{{ $source->subject }}</h3><p style="white-space:pre-wrap;overflow-wrap:anywhere">{{ $source->body }}</p>@endif
@else<p>Presupuesto {{ $source->snapshot['number']??'' }} · {{ $source->snapshot['service_name']??'' }}</p><p style="white-space:pre-wrap;overflow-wrap:anywhere">{{ $source->snapshot['content']['email_body']??'' }}</p>@endif
</div></div>
@stop
