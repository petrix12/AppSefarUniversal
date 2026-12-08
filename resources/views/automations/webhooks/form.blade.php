@extends('adminlte::page')
@section('title', $source->exists ? 'Configurar webhook' : 'Nueva fuente webhook')
@section('content_header')<h1>{{ $source->exists ? 'Configurar webhook' : 'Nueva fuente webhook' }}</h1>@stop
@section('content')
    <div data-role-ai-private="true">
    @if($errors->any())<div class="alert alert-danger" role="alert"><ul class="mb-0">@foreach($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul></div>@endif
    @if(session('success'))<div class="alert alert-success">{{ session('success') }}</div>@endif
    @if(session('one_time_secret'))<div class="alert alert-warning"><strong>Secreto, mostrar una sola vez:</strong><code class="ml-2">{{ \Illuminate\Support\Facades\Crypt::decryptString(session('one_time_secret')) }}</code></div>@endif
    @if($source->exists)
        <div class="card card-outline card-info"><div class="card-body"><div><strong>Endpoint:</strong> <code>{{ route('automation-webhooks.ingress', $source->source_key) }}</code></div><div class="text-muted">El secreto permanece cifrado y no se puede volver a consultar. Desactiva la fuente para detener ingresos.</div><p>Formato normalizado propio con HMAC SHA-256; HubSpot y monday.com requieren un adaptador o proxy compatible. No reemplaza ni modifica sus webhooks nativos.</p><p class="mb-0">Cuerpo: <code>{"event":"contact.updated","data":{"stage":"qualified"}}</code>. Firma: <code>sha256=HMAC_SHA256(secreto, timestamp + salto_de_línea + event_id + salto_de_línea + cuerpo_original)</code>. Usa los encabezados <code>X-Automation-Timestamp</code>, <code>X-Automation-Event-Id</code> y <code>X-Automation-Signature</code>.</p></div></div>
    @endif
    <form id="client-search" method="GET" action="{{ $source->exists ? route('admin.automation-webhooks.edit', $source) : route('admin.automation-webhooks.create') }}"></form>
    <form method="POST" action="{{ $source->exists ? route('admin.automation-webhooks.update', $source) : route('admin.automation-webhooks.store') }}">
        @csrf @if($source->exists)@method('PATCH')@endif
        <div class="card card-outline card-primary"><div class="card-body">
            <div class="form-group"><label>Nombre</label><input class="form-control" name="name" required maxlength="100" value="{{ old('name', $source->name) }}"></div>
            <div class="form-group"><label>Buscar representado por nombre o ID</label><div class="input-group"><input class="form-control" name="client_search" form="client-search" value="{{ request('client_search') }}" placeholder="Nombre o ID"><div class="input-group-append"><button class="btn btn-outline-secondary" form="client-search">Buscar</button></div></div><small class="text-muted">MVP: cada fuente queda vinculada a un representado fijo; no acepta IDs de usuario desde el webhook.</small></div>
            <div class="form-group"><label>Representado asociado</label><select class="form-control" name="client_id" required><option value="">Seleccionar…</option>@foreach($clients as $client)<option value="{{ $client->id }}" @selected((string)old('client_id', $source->client_id) === (string)$client->id)>{{ $client->name }} (ID {{ $client->id }})</option>@endforeach</select></div>
            <div class="form-group"><label>Eventos permitidos (uno por línea)</label><textarea class="form-control" name="allowed_events_text" rows="4" required>{{ old('allowed_events_text', implode("\n", $source->allowed_events ?? [])) }}</textarea></div>
            <div class="form-group"><label>Campos de data aceptados (uno por línea)</label><textarea class="form-control" name="allowed_data_fields_text" rows="4">{{ old('allowed_data_fields_text', implode("\n", $source->allowed_data_fields ?? [])) }}</textarea><small class="form-text text-muted">Se descartan campos no listados; solo se aceptan valores escalares. Cuerpo máximo 16 KiB. Las condiciones usan rutas como <code>webhook.data.stage</code>.</small></div>
            @if($source->exists)<div class="custom-control custom-switch"><input class="custom-control-input" type="checkbox" id="enabled" name="is_enabled" value="1" @checked(old('is_enabled', $source->is_enabled))><label class="custom-control-label" for="enabled">Fuente activa</label></div>@else<div class="text-muted">Las fuentes nuevas se crean desactivadas.</div>@endif
        </div><div class="card-footer"><button class="btn btn-primary">Guardar</button><a class="btn btn-outline-secondary" href="{{ route('admin.automation-webhooks.index') }}">Volver</a></div></div>
    </form>
    @if($source->exists)
        <div class="card"><div class="card-header">Crear reglas para estos eventos</div><div class="card-body">@foreach($source->allowed_events ?? [] as $event)<a class="btn btn-sm btn-outline-primary mr-1 mb-1" href="{{ route('automations.create', ['event' => app(\App\Services\AutomationWebhookService::class)->eventName($source, $event)]) }}">{{ $event }}</a>@endforeach</div></div>
        <form method="POST" action="{{ route('admin.automation-webhooks.dry-run', $source) }}" class="card">@csrf<div class="card-header">Simulación sin ejecutar acciones</div><div class="card-body"><div class="form-group"><label>Evento</label><select class="form-control" name="event">@foreach($source->allowed_events ?? [] as $event)<option>{{ $event }}</option>@endforeach</select></div><p class="text-muted">La simulación informa reglas y acciones que coincidirían; no crea ejecuciones ni ejecuta acciones. Los datos de prueba de este formulario se interpretan como texto.</p>
            @foreach($source->allowed_data_fields ?? [] as $field)
                <div class="form-group"><label for="test-{{ $loop->index }}">Dato de prueba: {{ $field }}</label><input class="form-control" id="test-{{ $loop->index }}" name="data[{{ $field }}]" maxlength="1000"></div>
            @endforeach
<button class="btn btn-outline-info">Simular</button></div></form>
    @endif
    @if(session()->has('webhook_preview'))
        <section class="card"><div class="card-body"><h2 class="h5">Resultado de la simulación</h2>
            <p>Coincidencias según las condiciones actuales. La fuente está {{ $source->is_enabled ? 'activa' : 'desactivada' }}; no se ejecutó ninguna acción.</p>
            @forelse(session('webhook_preview') as $match)
                <h3 class="h6">{{ $match['rule'] }} · {{ $match['is_active'] ? 'Regla activa' : 'Regla pausada' }}</h3>
                <ul>@foreach($match['actions'] as $action)<li>{{ ['create_task' => 'Crear tarea', 'notify_user' => 'Enviar aviso', 'set_custom_field' => 'Actualizar campo personalizado', 'move_workflow' => 'Mover flujo'][$action['type']] ?? $action['type'] }} · Espera: {{ $action['delay_minutes'] }} minutos · {{ $action['is_active'] ? 'Acción activa' : 'Acción pausada' }}</li>@endforeach</ul>
            @empty<p class="mb-0">Ninguna regla coincide con estos datos. Revisa el evento y las condiciones.</p>@endforelse
        </div></section>
    @endif
    </div>
@stop
