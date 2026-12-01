@extends('adminlte::page')
@section('title','Mis presupuestos')
@section('content_header')<h1>Mis presupuestos</h1>@stop
@section('content')
<div class="row">
@forelse($quotes as $quote)
@php
    $snapshot=$quote->status==='paid'?$quote->paymentOrder->snapshot:$quote->latestSentDelivery->snapshot;
    $current=$quote->latestSentDelivery->revision===$quote->profile->revision;
    $payable=$current && ($quote->servicio_id || $quote->status==='partially_paid') && in_array($quote->status,['sent','accepted','partially_paid'],true) && (!$quote->isExpired() || $quote->status==='partially_paid');
@endphp
<div class="col-lg-6"><div class="card"><div class="card-body"><h2 class="h5">{{ $snapshot['title'] }}</h2><p>{{ $snapshot['number'] }} · {{ $snapshot['service_name'] }}</p><p>{{ number_format((float)$snapshot['total'],2,',','.') }} {{ $snapshot['currency'] }} · {{ $current?(\App\Models\CrmQuote::STATUSES[$quote->status]??'En revisión'):'Actualización en preparación' }}</p><a class="btn btn-primary" href="{{ route('quotes.client.show',$quote) }}">{{ $quote->status==='paid'?'Ver mi comprobante':($payable?'Pagar ahora':'Ver presupuesto') }}</a></div></div></div>
@empty<div class="col"><p>No hay presupuestos asignados a su cuenta.</p></div>@endforelse
</div>{{ $quotes->links() }}
@stop
