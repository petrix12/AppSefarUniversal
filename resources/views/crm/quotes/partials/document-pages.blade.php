@php
    $c=$snapshot['content'];
    $lines=fn($value)=>array_values(array_filter(array_map('trim',preg_split('/\r?\n/',(string)$value))));
    $image=fn($path)=>!empty($pdf)?'data:'.(str_ends_with($path,'.jpeg')?'image/jpeg':'image/png').';base64,'.base64_encode(file_get_contents(public_path($path))):asset($path);
    $money=fn($amount)=>number_format((float)$amount,2,',','.').' '.$snapshot['currency'];
    $audit=($c['layout']??'')==='audit_portugal';
    $sefardi=\App\Services\CrmQuoteSefardiOffer::usesDesign($c);
@endphp
<article class="quote-sheet quote-intro-page {{ $sefardi?'quote-sefardi':'' }}">
    @include('crm.quotes.partials.document-header')
    <div class="quote-hero"><img src="{{ $image($sefardi?'img/quotes/naturaleza-sefardi.png':($audit?'img/quotes/auditoria-portugal.png':'img/quotes/derecho-genealogista.png')) }}" alt="Derecho Genealogista · Sefar Universal"></div>
    <div class="quote-body">
        <div class="quote-recipient">Respetado/a {{ $snapshot['recipient'] }} · Fecha: {{ $snapshot['issued_on'] }}<br>{{ $snapshot['number'] }} · Versión {{ $snapshot['revision'] }}</div>
        <h1>{{ $c['headline'] }}</h1>
        <p class="quote-subtitle">{{ $c['subtitle']??'' }}</p>
        @if(!empty($c['intro_title']))<h2>{{ $c['intro_title'] }}</h2>@endif
        <p>{{ $c['introduction'] }}</p>
        @if(!empty($snapshot['description']))<p>{{ $snapshot['description'] }}</p>@endif
        @if(!empty($c['benefits']))<h2>{{ $c['benefits_title']??'Servicio presupuestado' }}</h2><ul>@foreach($lines($c['benefits']) as $benefit)<li>{{ $benefit }}</li>@endforeach</ul>@endif
    </div>
    @include('crm.quotes.partials.document-footer')
</article>
<div class="quote-page-break"></div>
<article class="quote-sheet {{ $sefardi?'quote-sefardi':'' }}">
    @include('crm.quotes.partials.document-header')
    <div class="quote-hero quote-hero-secondary {{ $audit?'quote-audit-hero':'' }}"><img src="{{ $image($sefardi?'img/quotes/naturaleza-sefardi-legal.jpeg':($audit?'img/quotes/archivo-portugal.png':'img/quotes/estrategia-juridica.jpeg')) }}" alt="Su historia familiar y nuestro acompañamiento jurídico"></div>
    <div class="quote-body">
        <div class="quote-ribbon">Solución · {{ $snapshot['service_name'] }}</div>
        <h2>{{ $c['scope']??'Honorarios profesionales' }}</h2>
        <table class="quote-price"><thead><tr><th>Concepto</th><th class="quote-quantity">Cantidad</th><th class="quote-money">Importe</th></tr></thead><tbody>
        @foreach($snapshot['items'] as $item)<tr><td>{{ $item['description'] }}</td><td class="quote-quantity">{{ $item['quantity'] }}</td><td class="quote-money">{{ $money($item['amount']) }}</td></tr>@endforeach
        <tr><td colspan="2">Subtotal</td><td class="quote-money">{{ $money($snapshot['subtotal']) }}</td></tr>
        @if((float)$snapshot['tax_amount']>0)<tr><td colspan="2">Impuestos</td><td class="quote-money">{{ $money($snapshot['tax_amount']) }}</td></tr>@endif
        </tbody></table>
        <div class="quote-grand-total">Total: {{ $money($snapshot['total']) }}</div>
        @if(!empty($snapshot['valid_until']))<p>Válido hasta {{ \Carbon\Carbon::parse($snapshot['valid_until'])->format('d/m/Y') }}.</p>@endif
        @if(!empty($c['authority']))<h2>Nuestra autoridad profesional</h2><div class="quote-authority">@foreach($lines($c['authority']) as $statement)<p>{{ $statement }}</p>@endforeach</div>@endif
        <p>{{ $c['closing']??'' }}</p>
        @if($payUrl)<p><a class="quote-cta" href="{{ $payUrl }}">{{ $sefardi?'Elegir importe del pago':'Pagar ahora' }} · {{ $money($snapshot['total']) }}</a></p>@endif
        <p>{{ $c['conditions']??'' }}</p>
        <p style="font-size:12px">¿Tiene alguna duda? Atención al Representado: info@sefaruniversal.com · +34 911 980 993</p>
    </div>
    @include('crm.quotes.partials.document-footer')
</article>
