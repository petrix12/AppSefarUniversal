@extends('adminlte::page')
@section('title','Avisos y tareas de seguimiento')
@section('content_header')<h1>Avisos y tareas de seguimiento</h1><p class="text-muted">Comprueba quién debe atender al representado y qué avisos se registraron.</p>@stop
@section('content')
<div class="mb-3"><a href="{{ route('communications.index') }}" class="btn btn-outline-primary">Volver a Comunicaciones</a>@if(app(\App\Services\CommunicationAccess::class)->administrator(auth()->user())) <a href="{{ route('communications.settings') }}#communication-followup-settings" class="btn btn-outline-secondary">Configurar interesados</a>@endif</div>
<div class="card"><div class="table-responsive"><table class="table table-hover mb-0"><thead><tr><th>Representado</th><th>Actividad</th><th>Responsable</th><th>Seguimiento</th><th>Fecha</th><th></th></tr></thead><tbody>
@forelse($followups as $followup)<tr><td>{{ $followup->client?->name ?: $followup->lead?->nombre ?: 'Contacto no disponible' }}</td><td>{{ $followup->context['title'] }}<small class="d-block text-muted">{{ $followup->context['description'] }}</small></td><td>{{ $followup->owner?->name ?: 'Sin responsable' }}</td><td>{{ $followup->task_id?'Tarea #'.$followup->task_id:($followup->prepared_at?'Requiere revisión':'Preparando avisos y tarea') }}</td><td class="text-nowrap">{{ $followup->created_at->timezone('America/Caracas')->format('d/m/Y H:i') }}</td><td><a class="btn btn-sm btn-outline-primary" href="{{ route('communications.followups.show',$followup) }}">Revisar avisos</a></td></tr>@empty<tr><td colspan="6" class="text-center py-4 text-muted">Todavía no hay seguimientos generados.</td></tr>@endforelse
</tbody></table></div><div class="card-footer">{{ $followups->links() }}</div></div>
@stop
