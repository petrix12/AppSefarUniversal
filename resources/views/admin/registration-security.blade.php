@extends('adminlte::page')
@section('title', 'Registros y seguridad')
@section('content_header')
<h1>Registros y seguridad</h1><p class="text-muted mb-0">Identifica el origen de los registros, frena intentos repetidos y protege el acceso.</p>
@stop
@section('css')
<link rel="stylesheet" href="{{ asset('css/registration-security.css') }}">
@stop
@section('content')
<div class="registration-security">
@if(session('success'))<div class="alert alert-success" role="status">{{ session('success') }}</div>@endif
@if($errors->any())<div class="alert alert-danger" role="alert">{{ $errors->first() }}</div>@endif
<div class="row">
    <div class="col-md-4"><div class="card"><div class="card-body"><span class="text-muted">Registros públicos</span><h2 class="h4 mt-2">{{ $policy['paused'] ? 'En pausa' : 'Disponibles' }}</h2><p class="small mb-0">{{ $policy['per_minute'] }} intentos por minuto y {{ $policy['per_hour'] }} por hora, por IP.</p></div></div></div>
    <div class="col-md-4"><div class="card"><div class="card-body"><span class="text-muted">Cloudflare Turnstile</span><h2 class="h4 mt-2">{{ $captchaSettings['enabled'] ? ($captchaReady ? 'Activo' : 'Requiere revisión') : 'Pendiente de activar' }}</h2><p class="small mb-0">Protege el registro, el acceso, Google, banca online y todos los formularios y CTAs públicos.</p></div></div></div>
    <div class="col-md-4"><div class="card"><div class="card-body"><span class="text-muted">IP de esta sesión</span><h2 class="h4 mt-2 security-ip">{{ $currentIp ?: 'No identificada' }}</h2><p class="small mb-0">La pantalla impide añadir esta IP a los bloqueos.</p></div></div></div>
</div>
<details class="card" id="registration-protection-settings"><summary class="card-header">Bloqueos, pausa de emergencia y límites</summary><div class="card-body">
    <form method="POST" action="{{ route('registration-security.update') }}">@csrf @method('PUT')
        <div class="row"><div class="col-md-6 form-group"><label for="security-blocked-ips">IP bloqueadas</label><textarea id="security-blocked-ips" name="blocked_ips" rows="5" class="form-control" maxlength="6000">{{ old('blocked_ips', implode("\n", $policy['blocked_ips'])) }}</textarea><small class="form-text text-muted">Una IP por línea. Se bloquean sus solicitudes a la aplicación antes de procesarlas.</small></div>
        <div class="col-md-6"><input type="hidden" name="paused" value="0"><label class="d-block"><input type="checkbox" name="paused" value="1" @checked(old('paused', $policy['paused']))> Pausar temporalmente los registros públicos</label><p class="text-muted small">Durante la pausa se rechazan las altas nuevas. Los inicios de sesión y los pagos continúan disponibles.</p>@if($pauseForced)<p class="text-warning small">La pausa está forzada por PUBLIC_REGISTRATION_PAUSED en el servidor.</p>@endif
        <p class="small">Los formularios de servicios comparten el límite por IP, aunque cambien el correo o el servicio solicitado.</p></div></div>
        <h3 class="h5 mt-3">Datos de prueba y correos bloqueados</h3>
        <p class="small text-muted">Estas listas se aplican antes de guardar altas y respuestas públicas o iniciar un pago rápido. Cada lista admite hasta 100 entradas. Puedes vaciar una lista para desactivar ese filtro.</p>
        <div class="row">
            <div class="col-lg-6 form-group"><label for="security-blocked-name-terms">Palabras bloqueadas en nombres y apellidos</label><textarea id="security-blocked-name-terms" name="blocked_name_terms" rows="5" class="form-control" maxlength="6500">{{ old('blocked_name_terms', implode("\n", $policy['blocked_name_terms'])) }}</textarea><small class="form-text text-muted">Una palabra por línea. Detecta TEST2, Probe123 y testprobe; también mayúsculas, acentos y letras separadas como T.E.S.T. Conserva apellidos como Testa o Probert.</small></div>
            <div class="col-lg-6 form-group"><label for="security-blocked-email-terms">Palabras bloqueadas en correos</label><textarea id="security-blocked-email-terms" name="blocked_email_terms" rows="5" class="form-control" maxlength="6500">{{ old('blocked_email_terms', implode("\n", $policy['blocked_email_terms'])) }}</textarea><small class="form-text text-muted">Una palabra por línea. Se comprueba en el usuario y las partes del dominio, con variantes numéricas: test123, ex.com o sefarvzla. No bloquea «alex» por contener «ex».</small></div>
            <div class="col-lg-6 form-group"><label for="security-blocked-emails">Direcciones de correo bloqueadas</label><textarea id="security-blocked-emails" name="blocked_emails" rows="5" class="form-control" maxlength="26000">{{ old('blocked_emails', implode("\n", $policy['blocked_emails'])) }}</textarea><small class="form-text text-muted">Una dirección completa por línea, sin comodines. No modifica ni elimina cuentas anteriores.</small></div>
            <div class="col-lg-6 form-group"><label for="security-blocked-email-domains">Dominios de correo bloqueados</label><textarea id="security-blocked-email-domains" name="blocked_email_domains" rows="5" class="form-control" maxlength="26000">{{ old('blocked_email_domains', implode("\n", $policy['blocked_email_domains'])) }}</textarea><small class="form-text text-muted">Un dominio por línea, sin @ ni https. Incluye sus subdominios. Añade aquí un dominio si quieres impedir todas sus direcciones.</small></div>
        </div>
        <div class="form-group"><input type="hidden" name="email_verification_required" value="0"><label><input type="checkbox" name="email_verification_required" value="1" @checked(old('email_verification_required', $policy['email_verification_required']))> Confirmar por correo los registros nuevos</label><small class="form-text text-muted">Se envía un enlace antes de completar el alta. Las personas que ya tienen cuenta no necesitan otra verificación para entrar ni para continuar usando la app.</small></div>
        <div class="row">@foreach(['per_minute'=>'Registro: intentos por minuto','per_hour'=>'Registro: intentos por hora','login_per_minute'=>'Acceso: intentos por minuto','login_per_hour'=>'Acceso: intentos por hora','capture_per_minute'=>'Formularios: intentos por minuto','capture_per_hour'=>'Formularios: intentos por hora'] as $field=>$label)<div class="col-sm-6 col-lg-4 form-group"><label for="security-{{ $field }}">{{ $label }}</label><input id="security-{{ $field }}" name="{{ $field }}" type="number" min="1" max="{{ str_ends_with($field, 'minute') ? 60 : 1000 }}" class="form-control" required value="{{ old($field, $policy[$field]) }}"></div>@endforeach</div>
        <button class="btn btn-primary">Guardar protección</button>
    </form>
</div></details>
<details class="card" id="captcha-settings" @if(!$captchaSettings['enabled']) open @endif><summary class="card-header">Configurar Cloudflare Turnstile</summary><div class="card-body">
    <p>Crea un widget de tipo <strong>Managed</strong> en <a href="https://dash.cloudflare.com/?to=/:account/turnstile" target="_blank" rel="noopener noreferrer">Cloudflare Turnstile</a> y autoriza el dominio que muestra el formulario, incluido <strong>app.sefaruniversal.com</strong>. Mantén desactivada la opción de preautorización (Pre-clearance). Puedes conservar tu alojamiento y DNS actuales.</p>
    <form method="POST" action="{{ route('registration-security.captcha.credentials') }}" autocomplete="off">@csrf @method('PUT')
        <div class="row"><div class="col-md-6 form-group"><label for="turnstile-site-key">Clave pública (Site key)</label><input id="turnstile-site-key" name="turnstile_site_key" class="form-control" maxlength="100" required value="{{ old('turnstile_site_key', $captchaSettings['site_key']) }}"></div>
        <div class="col-md-6 form-group"><label for="turnstile-secret">Clave secreta (Secret key)</label><input id="turnstile-secret" name="turnstile_secret" type="password" class="form-control" maxlength="500" autocomplete="new-password" placeholder="Dejar vacía para conservar la guardada"><small class="form-text text-muted">Se guarda cifrada y no vuelve a mostrarse.</small></div></div>
        <div class="form-group"><label for="turnstile-hostnames">Dominios autorizados</label><textarea id="turnstile-hostnames" name="turnstile_hostnames" rows="2" class="form-control" required maxlength="2000">{{ old('turnstile_hostnames', implode("\n", $captchaSettings['hostnames'])) }}</textarea><small class="form-text text-muted">Los mismos dominios autorizados en Cloudflare, sin https ni rutas.</small></div>
        <button class="btn btn-outline-primary">1. Guardar claves</button>
    </form>
    @if($captchaSettings['site_key'])
    <div class="security-captcha-test mt-4 p-3 border rounded"><form method="POST" action="{{ route('registration-security.captcha.test') }}">@csrf
        <h3 class="h5">Prueba de seguridad</h3><p class="text-muted small">Completa el widget y confirma que la verificación funciona antes de activarla para todos.</p>
        <x-turnstile action="security_settings" :site-key="$captchaSettings['site_key']" :preview="true" />
        <button class="btn btn-outline-primary">2. Comprobar Turnstile</button> @if($captchaReady)<span class="badge badge-success ml-2">Prueba confirmada</span>@endif
    </form></div>
    @endif
    <form class="mt-4" method="POST" action="{{ route('registration-security.captcha.enable') }}">@csrf @method('PUT')
        <input type="hidden" name="enabled" value="{{ $captchaSettings['enabled'] ? 0 : 1 }}">
        <button class="btn {{ $captchaSettings['enabled'] ? 'btn-outline-secondary' : 'btn-primary' }}" @disabled(!$captchaSettings['enabled'] && !$captchaReady)>{{ $captchaSettings['enabled'] ? 'Desactivar Turnstile' : '3. Activar Turnstile en registro y acceso' }}</button>
    </form>
</div></details>
<div class="card"><div class="card-header"><h2 class="h5 mb-0">Origen de las solicitudes</h2></div><div class="card-body">
    <form method="GET" class="row"><div class="col-md-3 form-group"><label for="security-filter-ip">IP</label><input id="security-filter-ip" name="ip" class="form-control" value="{{ $filters['ip'] ?? '' }}" placeholder="IPv4 o IPv6"></div>
    <div class="col-md-3 form-group"><label for="security-filter-service">Servicio enviado</label><select id="security-filter-service" name="service" class="form-control"><option value="">Todos</option>@foreach($services as $service)<option @selected(($filters['service'] ?? '') === $service)>{{ $service }}</option>@endforeach</select></div>
    <div class="col-md-3 form-group"><label for="security-filter-outcome">Resultado</label><select id="security-filter-outcome" name="outcome" class="form-control"><option value="">Todos</option>@foreach($outcomes as $key=>$label)<option value="{{ $key }}" @selected(($filters['outcome'] ?? '') === $key)>{{ $label }}</option>@endforeach</select></div>
    <div class="col-md-3 form-group"><label for="security-filter-hours">Período</label><select id="security-filter-hours" name="hours" class="form-control">@foreach([24=>'Últimas 24 horas',72=>'Últimos 3 días',168=>'Últimos 7 días'] as $hours=>$label)<option value="{{ $hours }}" @selected($filters['hours'] === $hours)>{{ $label }}</option>@endforeach</select></div>
    <div class="col-12"><button class="btn btn-primary">Filtrar solicitudes</button> <a class="btn btn-outline-secondary" href="{{ route('registration-security.index') }}">Limpiar</a></div></form>
    <p class="small text-muted mt-3 mb-0">{{ $total }} eventos registrados. Los rechazos repetidos de una misma IP se muestrean una vez por minuto y motivo para proteger el rendimiento. La página de procedencia es declarada por el navegador; no identifica a una persona. Los eventos no incluyen contraseñas ni tokens de verificación.</p>
</div>
@if(!$ready)<div class="card-body"><div class="alert alert-warning">El bloqueo y los límites ya pueden operar. Aplica la migración de seguimiento para ver los nuevos eventos aquí. Mientras tanto, se escriben en el registro privado registration-security.</div></div>
@else
<div class="table-responsive"><table class="table table-hover mb-0"><thead><tr><th>Fecha · Caracas</th><th>IP y navegador</th><th>Formulario y servicio</th><th>Cuenta asociada</th><th>Resultado</th></tr></thead><tbody>
@forelse($events as $event)<tr><td class="text-nowrap">{{ $event->occurred_at->timezone('America/Caracas')->format('d/m/Y H:i:s') }}</td><td><a class="security-ip" href="{{ route('registration-security.index', array_merge($filters, ['ip'=>$event->ip_address])) }}">{{ $event->ip_address ?: 'IP no registrada' }}</a><small class="d-block text-muted">{{ \Illuminate\Support\Str::limit($event->user_agent, 100) }}</small>@if($event->peer_ip && $event->peer_ip !== $event->ip_address)<small class="d-block text-muted">Conexión del servidor: {{ $event->peer_ip }}</small>@endif</td>
<td><strong>{{ $event->method }} {{ $event->path }}</strong><span class="d-block">{{ $event->service ?: 'Sin servicio indicado' }}</span>@if($event->referrer)<small class="d-block text-muted security-origin">Procedencia declarada: {{ $event->referrer }}</small>@endif</td>
<td>@if($event->user){{ $event->user->name }}<small class="d-block text-muted">{{ $event->user->email }} · #{{ $event->user_id }}</small>@elseif($event->user_id)Cuenta #{{ $event->user_id }} no disponible @else Sin cuenta creada @endif</td>
<td>{{ $outcomes[$event->outcome] ?? $event->outcome }}<small class="d-block text-muted">HTTP {{ $event->status_code }}{{ $event->sampled ? ' · Muestreado' : '' }}</small></td></tr>
@empty<tr><td colspan="5" class="text-center py-4 text-muted">No hay eventos registrados con estos filtros. Los registros anteriores a esta protección no permiten reconstruir su IP de origen con certeza.</td></tr>@endforelse
</tbody></table></div><div class="card-footer">{{ $events->links() }}</div>
@endif</div>
@if($ips->isNotEmpty())<div class="card"><div class="card-header"><h2 class="h5 mb-0">IP con actividad registrada</h2></div><div class="card-body security-ip-list">@foreach($ips as $ip)<a class="btn btn-outline-primary" href="{{ route('registration-security.index', array_merge($filters, ['ip'=>$ip->ip_address])) }}">{{ $ip->ip_address }} <span class="badge badge-light ml-1">{{ $ip->total }}</span></a>@endforeach</div></div>@endif
</div>
@stop
