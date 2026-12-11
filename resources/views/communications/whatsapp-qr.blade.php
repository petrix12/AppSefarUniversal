@extends('adminlte::page')
@section('title','WhatsApp por QR')
@section('content_header')
<h1>WhatsApp por QR</h1><p class="text-muted">Vincula cada teléfono a su propia sesión y conserva sus conversaciones en la App.</p>
@stop
@section('content')
<div data-role-ai-private>
    @if(session('success'))<div class="alert alert-success">{{ session('success') }}</div>@endif
    @if($errors->any())<div class="alert alert-danger">{{ $errors->first() }}</div>@endif
    @if(!$ready)<div class="alert alert-warning">La vinculación por QR todavía no está habilitada. Puedes preparar las cuentas y vincular los teléfonos cuando esté disponible.</div>@endif
    <a class="btn btn-outline-primary mb-3" href="{{ route('communications.channel-accounts') }}">Números y redes sociales</a>
    <section class="card mb-4"><div class="card-body"><h2 class="h5">Preparar otro número</h2>
        <form method="POST" action="{{ route('communications.whatsapp-qr.store') }}">@csrf
            <label for="qr-label">Nombre del número</label><div class="input-group"><input id="qr-label" name="label" maxlength="80" class="form-control" placeholder="WhatsApp Atención" required><div class="input-group-append"><button class="btn btn-primary">Preparar número</button></div></div>
        </form>
    </div></section>
    <div class="row">
    @forelse($accounts as $account)
        <div class="col-12 col-lg-6 mb-3"><section class="card h-100 qr-account" data-state-url="{{ route('communications.whatsapp-qr.state',$account) }}">
            <div class="card-header"><strong>{{ $account->label }}</strong><span class="badge badge-light ml-2">Sesión QR</span></div>
            <div class="card-body">
                <p>Estado: <strong class="qr-status">{{ ['disconnected'=>'Desconectado','connecting'=>'Conectando','qr'=>'Esperando el escaneo','connected'=>'Conectado','logged_out'=>'Sesión cerrada','pause_pending'=>'Pausa por confirmar','logout_pending'=>'Cierre por confirmar','identity_mismatch'=>'Se vinculó otro número; prepara una cuenta nueva'][$account->status]??'Por comprobar' }}</strong></p>
                <p class="qr-phone">{{ $account->phone }}</p>
                <p class="small text-muted">Última importación: {{ $account->last_synced_at?->timezone('America/Caracas')->format('d/m/Y H:i') ?: 'Sin sincronización todavía' }}</p>
                <img class="qr-image img-fluid mb-3" style="max-width:260px" alt="QR para vincular este número de WhatsApp" hidden>
                <p class="qr-message small" aria-live="polite"></p>
                <div class="d-flex flex-wrap" style="gap:8px">
                    @foreach(['start'=>'Iniciar o reanudar','pause'=>'Pausar','logout'=>'Cerrar sesión'] as $action=>$label)
                    <form method="POST" action="{{ route('communications.whatsapp-qr.action',$account) }}">@csrf<input type="hidden" name="action" value="{{ $action }}"><button class="btn btn-sm {{ $action==='start'?'btn-primary':'btn-outline-secondary' }}" @disabled(!$ready)>{{ $label }}</button></form>
                    @endforeach
                    <button type="button" class="btn btn-sm btn-outline-primary qr-refresh" @disabled(!$ready)>Ver estado y QR</button>
                </div>
                <p class="small text-muted mt-3 mb-0">En el teléfono: WhatsApp → Dispositivos vinculados → Vincular dispositivo. Escanea únicamente el QR de esta cuenta.</p>
            </div>
        </section></div>
    @empty<div class="col-12"><div class="alert alert-light">Prepara un número para comenzar. Cada teléfono conserva su sesión por separado.</div></div>@endforelse
    </div>
</div>
@stop
@section('js')
<script>
(() => {
    const labels={disconnected:'Desconectado',connecting:'Conectando',qr:'Esperando el escaneo',connected:'Conectado',logged_out:'Sesión cerrada',unavailable:'Sin respuesta del puente',pause_pending:'Pausa por confirmar',logout_pending:'Cierre por confirmar',identity_mismatch:'Se vinculó otro número; prepara una cuenta nueva'};
    document.querySelectorAll('.qr-account').forEach(card=>{
        let timer=null;
        const refresh=async()=>{
            clearTimeout(timer);
            const image=card.querySelector('.qr-image'); image.hidden=true; image.removeAttribute('src');
            try {
                const response=await fetch(card.dataset.stateUrl,{credentials:'same-origin',cache:'no-store',headers:{Accept:'application/json'}});
                if(!response.ok) throw new Error('unavailable');
                const state=await response.json();
                card.querySelector('.qr-status').textContent=labels[state.status]||'Por comprobar';
                card.querySelector('.qr-phone').textContent=state.phone||'';
                card.querySelector('.qr-message').textContent=state.status==='qr'?'Escanea este QR desde el teléfono que deseas vincular.':'';
                if(state.status==='qr' && /^data:image\/png;base64,[A-Za-z0-9+/=]+$/.test(state.qr_data_url||'')){image.src=state.qr_data_url;image.hidden=false;}
                if(['qr','connecting'].includes(state.status)) timer=setTimeout(refresh,5000);
            } catch(error) {card.querySelector('.qr-message').textContent='No se pudo consultar el estado. Vuelve a intentarlo.';}
        };
        card.querySelector('.qr-refresh').addEventListener('click',refresh);
        window.addEventListener('pagehide',()=>clearTimeout(timer));
    });
})();
</script>
@stop
