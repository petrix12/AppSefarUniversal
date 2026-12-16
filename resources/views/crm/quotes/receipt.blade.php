@php
    $s=$order->payment_summary;
    $total=$s['quote_total_cents']??\App\Support\QuoteMoney::cents($order->snapshot['total']??$quote->total);
    $accumulated=$s['paid_total_cents']??\App\Support\QuoteMoney::cents($order->amount);
    $balance=$s['balance_cents']??max(0,$total-$accumulated);
    $money=fn($cents)=>format_money($cents/100,2,',','.').' '.$order->currency;
@endphp
<!doctype html><html lang="es"><head><meta charset="utf-8"><style>body{font-family:DejaVu Sans,sans-serif;color:#093143;font-size:12px;margin:35px}h1{border-bottom:3px solid #a17f48;padding-bottom:18px}table{width:100%;border-collapse:collapse}td{padding:12px;border-bottom:1px solid #dde5e8}.total{font-size:23px;color:#093143}small{color:#607783}.status{background:#e8f2f5;padding:15px;line-height:1.6;margin-top:20px}</style></head><body>
<h1>Sefar Universal · Comprobante de pago</h1>
<p>Presupuesto: <strong>{{ $order->snapshot['number']??$quote->quote_number }}</strong></p>
<p>Representado: {{ $order->snapshot['recipient']??$order->user?->name }}</p>
<p>Servicio: {{ $order->snapshot['service_name']??$quote->servicio?->nombre }}</p>
<table>
<tr><td>Pago</td><td>{{ $s['number']??1 }} · {{ \App\Support\QuoteMoney::cents($order->amount)<$total?'Abono al presupuesto':'Pago del presupuesto' }}</td></tr>
<tr><td>Fecha</td><td>{{ $order->paid_at->timezone('America/Caracas')->format($order->external_method ? 'd/m/Y' : 'd/m/Y H:i') }}</td></tr>
@if($order->external_method)<tr><td>Medio</td><td>{{ \App\Services\CrmQuoteExternalPayment::METHODS[$order->external_method] ?? 'Otro medio' }}</td></tr>@endif
<tr><td>Referencia</td><td>{{ $order->external_reference ?: $order->payment_intent_id }}</td></tr>
<tr><td>Comprobante de la app</td><td>{{ $order->factura_id }}</td></tr>
<tr><td>Importe de este pago</td><td class="total">{{ format_money((float)$order->amount,2,',','.') }} {{ $order->currency }}</td></tr>
<tr><td>Total del presupuesto</td><td>{{ $money($total) }}</td></tr>
<tr><td>Acumulado pagado</td><td>{{ $money($accumulated) }}</td></tr>
<tr><td>Saldo pendiente tras este pago</td><td><strong>{{ $money($balance) }}</strong></td></tr>
</table>
<p class="status">{{ $balance>0?'Abono confirmado. Puede consultar sus pagos y abonar el saldo restante desde la app.':'Presupuesto pagado en su totalidad. Gracias por confiar en Sefar Universal.' }}</p>
<p>{{ $order->external_method ? 'Pago recibido por otro medio y registrado por el equipo de Sefar Universal.' : 'Pago confirmado a través de la pasarela de App Sefar.' }}</p>
<small>Atención al Representado · info@sefaruniversal.com · +34 911 980 993</small>
</body></html>
