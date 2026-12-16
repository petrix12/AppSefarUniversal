@extends('adminlte::page')
@section('title', $quote->quote_number)
@section('content_header')
<div class="d-flex flex-wrap justify-content-between align-items-center"><h1>{{ $quote->quote_number }}</h1><a href="{{ route('crm.quotes.index') }}" class="btn btn-outline-secondary">Volver a presupuestos</a></div>
@stop
@section('content')
@php
    $profile=$quote->profile;
    $sentCurrent=$profile && $quote->deliveries->contains(fn ($d)=>$d->status==='sent' && $d->revision===$profile->revision && $d->kind==='initial');
    $uncertain=$quote->deliveries->contains(fn ($d)=>in_array($d->status,['reserved','uncertain']));
    $stops=['paid'=>'Pago confirmado','limit_reached'=>'Se enviaron los 3 recordatorios','manual'=>'Detenido por el equipo','interested'=>'Interés confirmado','question'=>'Consulta recibida','accepted'=>'Presupuesto aceptado','rejected'=>'Presupuesto rechazado','responded'=>'Respuesta registrada','unsubscribed'=>'Solicitud de no continuar','delivery_unconfirmed'=>'Envío pendiente de revisión','contact_changed'=>'Cambió el correo del contacto'];
    $deliveryStates=['reserved'=>'Preparando envío','sent'=>'Enviado','uncertain'=>'Revisar envío','failed'=>'Envío rechazado','skipped'=>'Envío omitido'];
    $mailStates=['accepted'=>'Aceptado por el proveedor','delivered'=>'Entregado','bounced'=>'Rebotado','complained'=>'Queja registrada','failed'=>'Fallo de envío'];
    $stops['partial_payment']='Abono confirmado';
    $stops['ses_access_denied']='Amazon SES rechazó el envío por falta de permisos.';
    $balanceStops=['paid'=>'Saldo pagado','manual'=>'Detenido por el equipo','opt_out'=>'El representado solicitó no recibir correos o respondió negativamente','email_blocked'=>'Correo suspendido por rebote o queja','client_blocked'=>'Expediente bloqueado','contact_changed'=>'El correo del contacto cambió','delivery_missing'=>'No se encontró la versión enviada'];
@endphp
@foreach(['success','error'] as $flash) @if(session($flash))<div class="alert alert-{{ $flash==='success'?'success':'warning' }}">{{ session($flash) }}</div>@endif @endforeach
@if($errors->any())<div class="alert alert-danger">{{ $errors->first() }}</div>@endif
<div class="row">
    <div class="col-lg-8"><div class="card card-outline card-primary"><div class="card-body">
        <h2 class="h4">{{ $quote->title }}</h2><p>{{ $quote->client?->name ?: $quote->lead?->nombre ?: 'Contacto no disponible' }} · {{ $quote->client?->email ?: $quote->lead?->email }}</p>
        <p><strong>Servicio:</strong> {{ $quote->servicio?->nombre ?: 'Asigne un servicio para habilitar envío y pago' }}<br><strong>Estado:</strong> {{ \App\Models\CrmQuote::STATUSES[$quote->status] ?? $quote->status }} · Versión {{ $profile?->revision ?: 1 }}<br><strong>Vigencia:</strong> {{ $quote->valid_until?->format('d/m/Y') ?: 'Sin fecha límite' }}</p>
        <p class="h3 mb-3">{{ format_money((float)$quote->total,2,',','.') }} {{ $quote->currency }}</p>
        @if($progress['paid_cents']>0)<p><strong>Pagado:</strong> {{ format_money($progress['paid_cents']/100,2,',','.') }} {{ $quote->currency }} · <strong>Saldo pendiente:</strong> {{ format_money($progress['balance_cents']/100,2,',','.') }} {{ $quote->currency }}</p>@endif
        <div class="d-flex flex-wrap" style="gap:8px">
            <a class="btn btn-primary" href="{{ route('communications.index',['quote'=>$quote->id,'folder'=>'replies']) }}">Conversación y respuestas</a>
            <a class="btn btn-outline-primary" target="_blank" rel="noopener" href="{{ route('crm.quotes.preview',$quote) }}">Vista previa</a>
            <a class="btn btn-outline-primary" target="_blank" rel="noopener" href="{{ route('crm.quotes.email-preview',$quote) }}">Vista previa del correo</a>
            <a class="btn btn-outline-primary" href="{{ route('crm.quotes.pdf',$quote) }}">Descargar PDF</a>
            <a class="btn btn-outline-primary" href="{{ route('crm.quote-batches.create',['servicio_id'=>$quote->servicio_id]) }}">Crear lote de este servicio</a>
            @can('admin.payments')@if($quote->client?->email)<a class="btn btn-outline-primary" href="{{ route('quick-payments.admin.index',['client_q'=>$quote->client->email]) }}">Conciliar pago de este representado</a>@endif@endcan
            @can('superadmin')
            @can('administrador')
            <form method="POST" action="{{ route('crm.quotes.destroy',$quote) }}" onsubmit="return confirm('¿Eliminar este presupuesto del listado activo? Se conservará su historial.');">@csrf @method('DELETE')<button class="btn btn-outline-danger" @disabled($quote->paymentOrders->isNotEmpty() || in_array($quote->status,['paid','partially_paid'],true) || $uncertain) @if($quote->paymentOrders->isNotEmpty() || in_array($quote->status,['paid','partially_paid'],true)) title="El historial financiero y sus comprobantes deben conservarse." @elseif($uncertain) title="Resuelva primero el envío pendiente de revisión." @endif>Eliminar presupuesto</button></form>
            @endcan
            @endcan
            @if(!$quote->paymentOrder && $quote->status!=='paid')<a class="btn btn-outline-secondary" href="{{ route('crm.quotes.edit',$quote) }}">Editar presupuesto</a>@endif
            @if($quote->status==='paid')<a class="btn btn-success" href="{{ route('crm.quotes.receipt',$quote) }}">Descargar comprobante</a>
            @elseif(in_array($quote->status,['draft','sent']) && !$quote->isExpired())
            <form method="POST" action="{{ route('crm.quotes.send',$quote) }}">@csrf<button class="btn btn-primary" @disabled($sentCurrent || $uncertain || !$quote->servicio_id)>Enviar por correo con Pagar ahora</button></form>
            @endif
        </div>
        @if($sentCurrent)<p class="small text-muted mt-3 mb-0">Esta versión ya se envió. Edite el presupuesto para preparar una nueva versión.</p>@endif
        @if($uncertain)<div class="alert alert-warning mt-3 mb-0">Hay un envío pendiente de revisión. Compruebe su registro con el proveedor antes de repetirlo.</div>@endif
        @if($quote->activePaymentOrder && $quote->status!=='paid')<div class="alert alert-info mt-3 mb-0">El representado inició el pago. El importe y las condiciones se conservan mientras se comprueba este mismo intento.</div>@endif
        @if($quote->status==='paid')<p class="small text-muted mt-3">Comprobante por correo: {{ ['pending'=>'Pendiente de envío','sending'=>'En comprobación','sent'=>'Enviado','blocked'=>'Dirección no disponible para correo','uncertain'=>'Envío pendiente de revisión','manual'=>'Disponible para descargar; no enviado automáticamente'][$quote->paymentOrder?->receipt_status]??'En revisión' }}.</p>@endif
    </div></div></div>
    <div class="col-lg-4"><div class="card"><div class="card-header"><h3 class="card-title">Seguimiento automático</h3></div><div class="card-body">
        <p><strong>{{ $profile?->followup_count ?: 0 }} de 3</strong> recordatorios · cada 15 días</p>
        @if($profile?->stopped_at)<p>{{ $stops[$profile->stop_reason] ?? 'Seguimiento detenido' }}</p>
        @elseif(!$profile?->followups_enabled)<p>Seguimiento desactivado.</p>
        @elseif($profile?->next_followup_at && $quote->status==='sent' && !$quote->isExpired())<p>Próximo envío: {{ $profile->next_followup_at->timezone('America/Caracas')->format('d/m/Y H:i') }}</p>
        @else<p>Sin envío automático programado.</p>@endif
        @if($profile && !$profile->stopped_at && $quote->status==='sent')<form method="POST" action="{{ route('crm.quotes.stop',$quote) }}">@csrf<button class="btn btn-outline-secondary btn-sm">Detener seguimiento</button></form>@endif
        @if($balanceFollowup && $quote->status==='partially_paid')<hr><p class="mb-1"><strong>Recordatorio del saldo</strong> · cada 30 días</p>
            @if($balanceFollowup->status==='scheduled' && $balanceFollowup->stop_reason==='response_pending')<p>En espera: hay una respuesta sin clasificar o atender. Revísela en la conversación.</p>
            @elseif($balanceFollowup->status==='scheduled' && $balanceFollowup->due_at)<p>{{ $balanceFollowup->due_at->isPast()?'Pendiente desde':'Próximo envío desde' }}: {{ $balanceFollowup->due_at->timezone('America/Caracas')->format('d/m/Y H:i') }}</p>
            @elseif($balanceFollowup->status==='processing')<p>Preparando envío.</p>
            @elseif($balanceFollowup->status==='review')<p>Envío pendiente de revisión antes de volver a intentarlo.</p>
            @else<p>{{ $balanceStops[$balanceFollowup->stop_reason]??'Recordatorios del saldo detenidos' }}.</p>@endif
            @if(in_array($balanceFollowup->status,['scheduled','processing']))<form method="POST" action="{{ route('crm.quotes.stop-balance-followups',$quote) }}">@csrf<button class="btn btn-outline-secondary btn-sm">Detener recordatorios del saldo</button></form>@endif
        @endif
        @if($profile?->responded_at)<hr><p class="mb-1"><strong>Respuesta recibida</strong> · {{ $profile->responded_at->format('d/m/Y H:i') }}</p><p class="mb-0" style="white-space:pre-line">{{ $profile->response_message }}</p>@endif
    </div></div></div>
</div>
@if($sentCurrent && in_array($quote->status,['sent','accepted','partially_paid','expired'],true) && $progress['balance_cents']>0)
<div class="card card-outline card-primary"><div class="card-header"><h3 class="card-title">Registrar abono recibido por otro medio</h3></div><div class="card-body">
    <p>Registre únicamente pagos ya verificados que no se hayan registrado antes en la app. El importe se descontará del saldo de este presupuesto. El comprobante quedará disponible para descargar.</p>
    @if($quote->activePaymentOrder)<div class="alert alert-warning">Hay un pago en curso o por comprobar. Resuélvalo antes de registrar un abono externo.</div>
    @else
    <form method="POST" action="{{ route('crm.quotes.external-payment',$quote) }}">@csrf
        <div class="form-row">
            <div class="form-group col-md-3"><label for="external-amount">Importe ({{ $quote->currency }})</label><input class="form-control" id="external-amount" name="amount" type="number" min="0.01" max="{{ \App\Support\QuoteMoney::decimal($progress['balance_cents']) }}" step="0.01" value="{{ old('amount') }}" required></div>
            <div class="form-group col-md-3"><label for="external-method">Medio de pago</label><select class="form-control" id="external-method" name="method" required><option value="">Seleccione un medio</option>@foreach(\App\Services\CrmQuoteExternalPayment::METHODS as $code=>$label)<option value="{{ $code }}" @selected(old('method')===$code)>{{ $label }}</option>@endforeach</select></div>
            <div class="form-group col-md-3"><label for="external-reference">Referencia o recibo</label><input class="form-control" id="external-reference" name="reference" type="text" maxlength="160" value="{{ old('reference') }}" required></div>
            <div class="form-group col-md-3"><label for="external-paid-on">Fecha del pago</label><input class="form-control" id="external-paid-on" name="paid_on" type="date" max="{{ now('America/Caracas')->toDateString() }}" value="{{ old('paid_on',now('America/Caracas')->toDateString()) }}" required></div>
        </div>
        <div class="form-check mb-3"><input class="form-check-input" type="checkbox" id="external-confirmed" name="confirmed" value="1" required><label class="form-check-label" for="external-confirmed">Confirmo que verifiqué que este pago fue recibido.</label></div>
        <button class="btn btn-primary">Registrar abono</button>
    </form>
    @endif
</div></div>
@endif
<div class="card"><div class="card-header"><h3 class="card-title">Historial de envío y actividad</h3></div><div class="card-body p-0 table-responsive">
<table class="table mb-0"><thead><tr><th>Envío</th><th>Destinatario</th><th>Entrega</th><th>Apertura detectada</th><th>Visita al presupuesto</th><th>PDF descargado</th></tr></thead><tbody>
@forelse($quote->deliveries as $delivery)
<tr><td>{{ $delivery->kind==='initial'?'Presupuesto':'Recordatorio '.$delivery->sequence }} · v{{ $delivery->revision }}<br><small>{{ $delivery->sent_at?->format('d/m/Y H:i') ?: $delivery->created_at->format('d/m/Y H:i') }}</small></td><td>{{ $delivery->recipient_email }}</td><td>{{ $deliveryStates[$delivery->status] ?? $delivery->status }}@if($delivery->mailLog)<br><small>{{ $mailStates[$delivery->mailLog->status] ?? 'En comprobación' }}@if($delivery->mailLog->error_code) · {{ $delivery->mailLog->error_code }}@endif</small>@if(app(\App\Services\CrmQuoteSesFailure::class)->permissionDenied($delivery))<br><small>{{ app(\App\Services\CrmQuoteSesFailure::class)->description($delivery) }}</small>@endif @if($delivery->mailLog->provider_message_id)<br><small>Referencia SES: {{ $delivery->mailLog->provider_message_id }}</small>@endif @endif</td><td>{{ $delivery->opened_at?->format('d/m/Y H:i') ?: 'Sin señal' }}</td><td>{{ $delivery->viewed_at?->format('d/m/Y H:i') ?: 'Sin visita' }}</td><td>{{ $delivery->pdf_downloaded_at?->format('d/m/Y H:i') ?: 'Sin señal' }}</td></tr>
@empty<tr><td colspan="6" class="text-muted text-center py-4">Este presupuesto todavía no se ha enviado.</td></tr>@endforelse
</tbody></table></div><div class="card-footer small text-muted">Las aperturas pueden proceder de filtros o aplicaciones de correo. Una apertura o visita no confirma lectura ni aceptación. Las respuestas por correo o teléfono deben registrarse abajo para detener el seguimiento.</div></div>
@if($quote->paymentOrders->where('status','paid')->isNotEmpty())
<div class="card"><div class="card-header"><h3 class="card-title">Abonos y comprobantes</h3></div><div class="card-body table-responsive p-0"><table class="table mb-0"><thead><tr><th>Pago</th><th>Fecha</th><th>Medio y referencia</th><th>Importe</th><th>Saldo tras el pago</th><th>Comprobante</th></tr></thead><tbody>@foreach($quote->paymentOrders->where('status','paid') as $payment)<tr><td>{{ $payment->payment_summary['number']??$loop->iteration }}</td><td>{{ $payment->paid_at->timezone('America/Caracas')->format($payment->external_method?'d/m/Y':'d/m/Y H:i') }}</td><td>@if($payment->external_method){{ \App\Services\CrmQuoteExternalPayment::METHODS[$payment->external_method]??'Otro medio' }} · {{ $payment->external_reference }}<br><small>Registrado por {{ $payment->recordedBy?->name ?: 'el equipo' }}</small>@elseif($payment->purchase?->source==='quick_payment')Pago rápido · {{ $payment->payment_intent_id }}<br><small>Conciliado por {{ $payment->recordedBy?->name ?: 'el equipo' }}</small>@else Pasarela de la app @endif</td><td>{{ format_money((float)$payment->amount,2,',','.') }} {{ $payment->currency }}</td><td>{{ format_money(($payment->payment_summary['balance_cents']??0)/100,2,',','.') }} {{ $payment->currency }}</td><td><a href="{{ route('crm.quotes.receipt',['quote'=>$quote,'payment'=>$payment->id]) }}">Descargar comprobante #{{ $payment->factura_id }}</a></td></tr>@endforeach</tbody></table></div></div>
@endif
@if(!in_array($quote->status,['paid','partially_paid'],true))
<div class="card"><div class="card-header"><h3 class="card-title">Registrar respuesta recibida por correo o teléfono</h3></div><div class="card-body"><form method="POST" action="{{ route('crm.quotes.response',$quote) }}">@csrf<div class="form-row"><div class="form-group col-md-4"><label>Respuesta</label><select name="kind" class="form-control"><option value="responded">Respondió al presupuesto</option><option value="interested">Desea continuar</option><option value="accepted">Aceptó el presupuesto</option><option value="question">Tiene una consulta</option><option value="rejected">Rechaza el presupuesto</option><option value="unsubscribed">No desea más recordatorios</option></select></div><div class="form-group col-md-8"><label>Detalle</label><textarea name="message" class="form-control" maxlength="3000" rows="2"></textarea></div></div><button class="btn btn-primary">Guardar respuesta y detener seguimiento</button></form></div></div>
@endif
@stop
