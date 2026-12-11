@extends('adminlte::page')
@section('title','Seguimiento de presupuestos')
@section('content_header')
<div class="d-flex flex-wrap align-items-center justify-content-between"><div><h1 class="mb-1">Seguimiento de presupuestos</h1><p class="text-muted mb-0">De la propuesta al pago, con cada siguiente paso a la vista.</p></div><div class="qd-toolbar"><a href="{{ route('crm.quotes.index') }}" class="btn btn-outline-primary">Todos los presupuestos</a><a href="{{ route('crm.quote-batches.index') }}" class="btn btn-outline-primary">Envíos por lotes</a><a href="{{ route('crm.quotes.create') }}" class="btn btn-primary">Nuevo presupuesto</a></div></div>
@stop
@section('css')<link rel="stylesheet" href="{{ asset('css/crm-quote-workspace.css') }}"><link rel="stylesheet" href="{{ asset('css/crm-quote-dashboard.css') }}">@stop
@section('content')
@php
    $stats=$dashboard['stats']; $total=max(1,$stats['total']);
    $focusUrl=fn($focus)=>route('crm.quotes.dashboard',array_filter(array_merge($filters,['focus'=>$focus])));
    $money=fn($value)=>number_format((float)$value,2,',','.');
    $tz='America/Caracas';
@endphp
<div class="quote-workspace quote-dashboard">
@if($errors->any())<div class="alert alert-danger">{{ $errors->first() }}</div>@endif
<section class="qw-panel"><form method="GET" action="{{ route('crm.quotes.dashboard') }}">
<div class="form-row align-items-end">
<div class="form-group col-md-2"><label for="qd-from">Creado desde</label><input id="qd-from" type="date" name="from" class="form-control" value="{{ $filters['from']??'' }}"></div>
<div class="form-group col-md-2"><label for="qd-to">Hasta</label><input id="qd-to" type="date" name="to" class="form-control" value="{{ $filters['to']??'' }}"></div>
<div class="form-group col-md-3"><label for="qd-service">Servicio</label><select id="qd-service" name="servicio_id" class="form-control"><option value="">Todos los servicios</option>@foreach($services as $service)<option value="{{ $service->id }}" @selected((int)($filters['servicio_id']??0)===$service->id)>{{ $service->nombre }}</option>@endforeach</select></div>
<div class="form-group col-md-2"><label for="qd-currency">Moneda</label><select id="qd-currency" name="currency" class="form-control"><option value="">Todas</option>@foreach(['EUR','USD','GBP'] as $currency)<option @selected(($filters['currency']??'')===$currency)>{{ $currency }}</option>@endforeach</select></div>
<div class="form-group col-md-3"><label for="qd-search">Buscar</label><input id="qd-search" name="q" class="form-control" value="{{ $filters['q']??'' }}" placeholder="Número, nombre o correo"></div>
</div><div class="qd-toolbar"><button class="btn btn-primary">Aplicar filtros</button><a class="btn btn-outline-secondary" href="{{ route('crm.quotes.dashboard') }}">Limpiar</a><a class="btn btn-link btn-sm" href="{{ route('crm.quotes.dashboard',array_filter(array_merge($filters,['from'=>now($tz)->subDays(29)->toDateString(),'to'=>now($tz)->toDateString(),'focus'=>null]))) }}">Últimos 30 días</a><a class="btn btn-link btn-sm" href="{{ route('crm.quotes.dashboard',array_filter(array_merge($filters,['from'=>now($tz)->startOfMonth()->toDateString(),'to'=>now($tz)->toDateString(),'focus'=>null]))) }}">Este mes</a></div>
<p class="qd-caption">El período filtra la fecha de creación del presupuesto. Los pagos y la actividad muestran su acumulado hasta hoy.</p></form></section>
<section class="qd-grid qd-grid-five" aria-label="Resumen de presupuestos">
<a class="qd-kpi" href="{{ $focusUrl('sent') }}"><i class="fas fa-paper-plane" aria-hidden="true"></i><span class="qd-kpi-label">Presupuestos enviados</span><strong class="qd-kpi-value">{{ $stats['sent'] }}</strong><span class="qd-kpi-note">{{ $stats['total'] }} presupuestos en total</span></a>
<a class="qd-kpi" href="{{ $focusUrl('delivered') }}"><i class="fas fa-envelope-open" aria-hidden="true"></i><span class="qd-kpi-label">Entregados</span><strong class="qd-kpi-value">{{ $stats['delivered'] }}</strong><span class="qd-kpi-note">Entrega confirmada por el servidor de correo</span></a>
<a class="qd-kpi" href="{{ $focusUrl('visited') }}"><i class="fas fa-eye" aria-hidden="true"></i><span class="qd-kpi-label">Propuestas visitadas</span><strong class="qd-kpi-value">{{ $stats['viewed'] }}</strong><span class="qd-kpi-note">{{ $stats['responded'] }} con respuesta registrada</span></a>
<a class="qd-kpi" href="{{ $focusUrl('fully_paid') }}"><i class="fas fa-check-circle" aria-hidden="true"></i><span class="qd-kpi-label">Pagados completos</span><strong class="qd-kpi-value">{{ $stats['fully_paid'] }}</strong><span class="qd-kpi-note">Saldo cubierto con pagos confirmados</span></a>
<a class="qd-kpi qd-kpi-attention" href="{{ $focusUrl('undelivered') }}"><i class="fas fa-envelope" aria-hidden="true"></i><span class="qd-kpi-label">Correos no entregados</span><strong class="qd-kpi-value">{{ $stats['undelivered'] }}</strong><span class="qd-kpi-note">Rechazos del proveedor y rebotes</span></a>
</section>
<section class="qw-panel qd-toolbar"><a class="btn btn-primary" href="{{ route('communications.index',['folder'=>'replies']) }}"><i class="fas fa-inbox" aria-hidden="true"></i> Respuestas a presupuestos</a><a class="btn btn-outline-primary" href="{{ $focusUrl('responded') }}">{{ $stats['responded'] }} con respuesta</a><a class="btn btn-outline-secondary" href="{{ $focusUrl('partially_paid') }}">{{ $dashboard['stages']['partially_paid']??0 }} con abonos</a><a class="btn btn-outline-secondary" href="{{ $focusUrl('attention') }}">{{ $stats['attention'] }} necesitan atención</a><span class="text-muted small">Las negativas del representado se revisan en Respuestas; los fallos de correo, en No entregados.</span></section>
<section class="qd-money-grid" aria-label="Importes por moneda">
@forelse($dashboard['money'] as $amount)<div class="qw-panel qd-money"><div class="qd-money-header"><h2>Resumen económico</h2><span class="qd-currency">{{ $amount->currency }}</span></div><dl><div><dt>Cotizado</dt><dd>{{ $money($amount->quoted) }}</dd></div><div><dt>Saldo de propuestas vigentes</dt><dd>{{ $money($amount->balance) }}</dd></div><div class="qd-collected"><dt>Cobrado acumulado</dt><dd>{{ $money($amount->collected) }}</dd></div></dl></div>
@empty<div class="qw-panel qd-empty">No hay importes para los filtros seleccionados.</div>@endforelse
</section>
<div class="row"><div class="col-lg-4"><section class="qw-panel h-100"><h2 class="qd-section-title">Estado de las propuestas</h2>
@foreach($statuses as $status=>$label)
@php
    $count=(int)($dashboard['stages'][$status]??0);
@endphp
<div class="qd-bar-row"><div class="qd-bar-label"><span>{{ $label }}</span><strong>{{ $count }}</strong></div><div class="qd-bar-track" role="img" aria-label="{{ $label }}: {{ $count }}"><div class="qd-bar-fill" style="width:{{ round($count*100/$total,1) }}%"></div></div></div>
@endforeach
<p class="qd-caption">Las propuestas vencidas por fecha se muestran como vencidas. Los abonos conservan sus condiciones.</p></section></div>
<div class="col-lg-4"><section class="qw-panel h-100"><h2 class="qd-section-title">Actividad registrada</h2><ul class="qd-activity"><li>Versiones enviadas <strong>{{ $stats['sent'] }}</strong></li><li>Apertura de imágenes del correo <strong>{{ $stats['opened'] }}</strong></li><li>Visita a la propuesta <strong>{{ $stats['viewed'] }}</strong></li><li>Descarga del PDF <strong>{{ $stats['downloaded'] }}</strong></li><li>Respuestas registradas <strong>{{ $stats['responded'] }}</strong></li><li>En espera de respuesta <strong>{{ $stats['awaiting'] }}</strong></li></ul><p class="qd-caption">Una propuesta cuenta una sola vez, aunque tenga varios correos. Las aperturas y visitas son señales técnicas; no confirman lectura.</p></section></div>
<div class="col-lg-4"><section class="qw-panel h-100"><h2 class="qd-section-title">Próximos seguimientos</h2>@forelse($dashboard['upcoming'] as $next)<div class="qd-upcoming"><div><a href="{{ route('crm.quotes.show',$next) }}">{{ $next->client?->name ?: $next->lead?->nombre ?: $next->quote_number }}</a><small>{{ $next->quote_number }} · Recordatorio {{ $next->profile->followup_count+1 }}/3</small></div><div class="qd-time {{ $next->profile->next_followup_at->isPast()?'is-due':'' }}">{{ $next->profile->next_followup_at->timezone($tz)->format('d/m H:i') }}<small>{{ $next->profile->next_followup_at->isPast()?'Vencido':'Programado' }}</small></div></div>@empty<p class="qd-caption">No hay recordatorios programados para estos presupuestos.</p>@endforelse
<p class="qd-caption">Horario de Caracas · hasta tres recordatorios, cada quince días.</p><a class="qd-attention-link" href="{{ $focusUrl('mail_issue') }}">Incidencias de correo <strong>{{ $stats['mail_issues'] }}</strong></a><a class="qd-attention-link" href="{{ $focusUrl('payment_issue') }}">Pagos por comprobar <strong>{{ $stats['payment_issues'] }}</strong></a></section></div></div>
<section class="qw-panel mt-4"><h2 class="qd-section-title">Presupuestos y siguientes pasos</h2><nav class="qd-tabs" aria-label="Filtrar seguimiento">@foreach($focuses as $key=>$label)<a class="qd-tab {{ $dashboard['focus']===$key?'is-active':'' }}" href="{{ $focusUrl($key) }}" @if($dashboard['focus']===$key) aria-current="page" @endif>{{ $label }}</a>@endforeach</nav>
<div class="table-responsive"><table class="table qd-table mb-0"><thead><tr><th>Representado</th><th>Propuesta</th><th>Actividad de la versión actual</th><th>Importes</th><th>Seguimiento</th><th></th></tr></thead><tbody>
@forelse($dashboard['quotes'] as $quote)
@php
    $expired=$quote->status==='expired' || ($quote->isExpired() && in_array($quote->status,['draft','sent','accepted'],true));
    $displayStatus=$expired?'expired':$quote->status;
    $delivery=$quote->latestSentDelivery; $current=$delivery && $delivery->revision===$quote->profile?->revision;
    $paid=(float)($quote->confirmed_amount??0);
@endphp
<tr><td><strong>{{ $quote->client?->name ?: $quote->lead?->nombre ?: 'Contacto no disponible' }}</strong><small>{{ $quote->client?->email ?: $quote->lead?->email }}</small></td><td><a href="{{ route('crm.quotes.show',$quote) }}"><strong>{{ $quote->quote_number }}</strong></a><small>{{ $quote->servicio?->nombre ?: $quote->title }}</small><span class="badge badge-{{ $displayStatus==='paid'?'success':($displayStatus==='partially_paid'?'info':'secondary') }} mt-1">{{ $statuses[$displayStatus]??$displayStatus }}</span></td>
<td>@if($quote->has_mail_issue)<span class="qd-signal"><i class="fas fa-exclamation-circle" aria-hidden="true"></i>Envío por revisar</span>@elseif($current)<span class="qd-signal"><i class="fas fa-envelope" aria-hidden="true"></i>{{ \App\Models\AppMailLog::STATUSES[$delivery->mailLog?->status]??'Correo enviado' }}</span>@else<span class="qd-signal text-muted">Versión pendiente de envío</span>@endif
@if($quote->has_payment_issue)<span class="qd-signal"><i class="fas fa-credit-card" aria-hidden="true"></i>Pago por comprobar</span>@endif
@if($quote->last_viewed_at)<span class="qd-signal"><i class="fas fa-eye" aria-hidden="true"></i>Propuesta visitada {{ \Carbon\Carbon::parse($quote->last_viewed_at)->timezone($tz)->format('d/m') }}</span>@endif
@if($quote->last_downloaded_at)<span class="qd-signal"><i class="fas fa-file-pdf" aria-hidden="true"></i>PDF descargado</span>@endif
@if($quote->profile?->responded_at)<span class="qd-signal"><i class="fas fa-comment" aria-hidden="true"></i>Respuesta registrada</span>@endif</td>
<td><span class="qd-amount">{{ $money($quote->total) }} {{ $quote->currency }}</span><small>Pagado: {{ $money($paid) }}<br>Saldo: {{ $money(max(0,(float)$quote->total-$paid)) }}</small></td><td><strong>{{ $quote->profile?->followup_count??0 }}/3 recordatorios</strong>@if($quote->profile?->next_followup_at && !$quote->profile->stopped_at)<small>Próximo: {{ $quote->profile->next_followup_at->timezone($tz)->format('d/m/Y H:i') }}</small>@elseif($quote->profile?->stopped_at)<small>Seguimiento detenido</small>@else<small>Sin recordatorio programado</small>@endif</td><td><a class="btn btn-sm btn-outline-primary" href="{{ route('crm.quotes.show',$quote) }}">Revisar</a></td></tr>
@empty<tr><td colspan="6" class="qd-empty">No hay presupuestos en esta vista.</td></tr>@endforelse
</tbody></table></div>@if($dashboard['quotes']->hasPages())<div class="mt-3">{{ $dashboard['quotes']->links() }}</div>@endif
</section></div>
@stop
