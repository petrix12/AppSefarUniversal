@extends('adminlte::page')
@section('title','Números y redes sociales')
@section('content_header')
<h1>Números y redes sociales</h1>
<p class="text-muted">Identifica cada número o cuenta y abre su historial por separado.</p>
@stop
@section('content')
<div data-role-ai-private>
    @if(session('success'))<div class="alert alert-success">{{ session('success') }}</div>@endif
    @if($errors->any())<div class="alert alert-danger">{{ $errors->first() }}</div>@endif
    <div class="d-flex flex-wrap mb-3" style="gap:10px"><a class="btn btn-primary" href="{{ route('communications.index') }}">Abrir bandeja unificada</a><a class="btn btn-outline-primary" href="{{ route('communications.whatsapp-qr') }}">Vincular teléfonos por QR</a><a class="btn btn-outline-primary" href="{{ route('admin.integrations.brightbean.index') }}">Cloud API y redes en BrightBean</a></div>
    <div class="alert alert-info">Estas cuentas tienen historial sincronizado en la App. La última actividad no confirma que su conexión siga activa. Cambiar su nombre aquí no conecta ni desconecta números y no inicia envíos.</div>
    <div class="row">
        @forelse($accounts as $account)
        <div class="col-12 col-lg-6 mb-3"><section class="card h-100">
            <div class="card-header"><strong>{{ $account['label'] }}</strong><span class="badge badge-light ml-2">{{ config('communications.channels.'.$account['channel'],$account['channel']) }}{{ $account['channel']==='whatsapp'?($account['workspace_id']===\App\Services\WhatsappQrMessaging::WORKSPACE?' · QR':' · Cloud API'):'' }}</span></div>
            <div class="card-body">
                <p>{{ $account['thread_count'] }} conversaciones · Última actividad: {{ $account['last_message_at']?->timezone('America/Caracas')->format('d/m/Y H:i') ?: 'Sin fecha' }}</p>
                <small class="text-muted d-block mb-3">Conexión {{ $account['connection_id'] }} · Espacio {{ $account['workspace_id'] }}</small>
                <form method="POST" action="{{ route('communications.channel-accounts.update',$account['key']) }}">@csrf @method('PUT')
                    <label for="account-{{ $account['key'] }}">Nombre para identificar el número o la cuenta</label>
                    <div class="input-group"><input class="form-control" id="account-{{ $account['key'] }}" name="label" value="{{ $account['label'] }}" maxlength="80" required><div class="input-group-append"><button class="btn btn-outline-primary">Guardar nombre</button></div></div>
                </form>
                <a class="btn btn-sm btn-primary mt-3" href="{{ route('communications.index',['account'=>$account['key']]) }}">Ver conversaciones de esta cuenta</a>
            </div>
        </section></div>
        @empty
        <div class="col-12"><div class="card card-body"><h2 class="h5">Todavía no hay cuentas con historial sincronizado</h2><p class="mb-0">Revisa las conexiones y el puente existente de BrightBean. La App mostrará cada cuenta cuando reciba su historial.</p></div></div>
        @endforelse
    </div>
</div>
@stop
