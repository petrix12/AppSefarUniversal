<!doctype html><html lang="es"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><meta name="robots" content="noindex,nofollow"><meta name="referrer" content="no-referrer"><title>{{ $snapshot['number'] }} · Sefar Universal</title><link rel="stylesheet" href="{{ asset('css/sefar.css') }}"><link rel="stylesheet" href="{{ asset('css/crm-quotes.css') }}"></head>
<body><main class="quote-shell">
<section class="quote-actions">
@if($quote->status==='paid')<strong>Este presupuesto ya está pagado.</strong><a href="{{ $payUrl }}">Ver mis pagos y comprobantes</a>
@elseif($delivery->revision!==$quote->profile->revision)<strong>Existe una versión más reciente. Solicítela a Atención al Representado.</strong>
@elseif(($quote->isExpired() && $quote->status!=='partially_paid') || in_array($quote->status,['rejected','expired']))<strong>Solicite actualizar esta propuesta antes de pagar.</strong>
@else<a href="{{ $payUrl }}" class="quote-cta">Pagar ahora</a>@endif
<a href="{{ route('quotes.public.pdf',$delivery->token) }}">Descargar presupuesto PDF</a>
</section>
@if($quote->status==='partially_paid')<section class="quote-actions"><strong>Abonos confirmados: {{ number_format($quote->paidCents()/100,2,',','.') }} {{ $quote->currency }} · Saldo pendiente: {{ number_format($quote->balanceCents()/100,2,',','.') }} {{ $quote->currency }}</strong></section>@endif
@include('crm.quotes.partials.document-pages',['payUrl'=>($quote->status==='sent' && !$quote->isExpired() && $delivery->revision===$quote->profile->revision)?$payUrl:null])
<section class="quote-response" id="responder"><h2>¿Cómo desea continuar?</h2>
@if(session('success'))<p class="quote-notice">{{ session('success') }}</p>@endif
@if($errors->any())<p class="quote-notice">{{ $errors->first() }}</p>@endif
@if($quote->profile->responded_at)<p>Respuesta registrada: {{ ['interested'=>'Desea continuar','question'=>'Tiene una consulta','accepted'=>'Presupuesto aceptado','rejected'=>'No está interesado','unsubscribed'=>'No desea recordatorios','responded'=>'Respondió a nuestro equipo'][$quote->profile->response_kind]??'Recibida' }}.</p>@endif
@if(!in_array($quote->status,['paid','partially_paid'],true) && $delivery->revision===$quote->profile->revision)
<form method="POST" action="{{ route('quotes.public.response',$delivery->token) }}">@csrf
<input type="hidden" name="response_key" value="{{ (string) \Illuminate\Support\Str::uuid() }}">
<label for="quote-response-kind">Su respuesta</label><select id="quote-response-kind" name="kind" required><option value="interested">Me interesa, quiero continuar</option><option value="question">Tengo una consulta</option><option value="rejected">No estoy interesado</option><option value="unsubscribed">No deseo más recordatorios</option></select>
<label for="quote-response-message">Mensaje para nuestro equipo (opcional)</label><textarea id="quote-response-message" name="message" rows="3" maxlength="3000"></textarea>
<button class="quote-cta quote-button">Enviar mi respuesta</button></form>
@endif
<p>info@sefaruniversal.com · +34 911 980 993</p></section>
</main></body></html>
