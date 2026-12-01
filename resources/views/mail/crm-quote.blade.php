@component('mail.layouts.base',['title'=>$snapshot['title'],'preheader'=>'Su propuesta de '.$snapshot['service_name'].' está disponible.'])
<h1>{{ $delivery->kind==='followup'?'¿Desea continuar con su propuesta?':$snapshot['title'] }}</h1>
@if($delivery->kind==='followup')
<p>Respetado/a {{ $snapshot['recipient'] }},</p>
<p>Hace unos días le enviamos su presupuesto de <strong>{{ $snapshot['service_name'] }}</strong>. ¿Ha podido revisarlo? Queremos saber si desea continuar o necesita aclarar alguna duda.</p>
@else
@foreach(preg_split('/\R\s*\R/',app(\App\Services\CrmQuoteTemplates::class)->personalize($snapshot['content']['email_body'],$snapshot)) as $paragraph)
@if(str_starts_with(trim($paragraph),'- '))<ul>@foreach(preg_split('/\R/',$paragraph) as $line)<li>{{ ltrim($line,'- ') }}</li>@endforeach</ul>
@else<p>{!! nl2br(e($paragraph)) !!}</p>@endif
@endforeach
@endif
<p><strong>{{ $snapshot['number'] }}</strong> · {{ number_format((float)$snapshot['total'],2,',','.') }} {{ $snapshot['currency'] }}</p>
@include('mail.partials.action',['url'=>$payUrl,'label'=>'Pagar ahora'])
<p style="text-align:center"><a href="{{ $url }}">Ver mi presupuesto y responder</a></p>
<p>Adjuntamos su presupuesto en PDF. Si necesita ayuda, contacte con Atención al Representado. Puede responder a este correo.</p>
<p style="font-size:12px"><a href="{{ $url }}#responder">Indicar interés, hacer una consulta o detener los recordatorios</a></p>
<img src="{{ route('quotes.public.open',$delivery->token) }}" alt="" width="1" height="1" style="display:block;border:0">
@endcomponent
