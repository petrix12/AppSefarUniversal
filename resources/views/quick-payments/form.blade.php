@extends('crm.quotes.layouts.public')
@section('title', 'Banca Online 2026')
@section('public_brand_title', 'Banca Online 2026')
@section('css')
<style>.quick-payment-shell{max-width:520px;margin-inline:auto}</style>
@stop
@section('content')
<div class="quick-payment-shell sefar-card">
    <div class="sefar-card-header"><div><h1>Realizar un pago</h1><p>Completa tus datos y el importe en euros para continuar.</p></div></div>
    @if(! $configured)<div class="alert alert-warning" role="status">El pago en línea no está disponible en este momento. Inténtalo más tarde.</div>@endif
    @if($errors->any())<div class="alert alert-danger" role="alert">{{ $errors->first() }}</div>@endif
    <form class="sefar-form" method="POST" action="{{ route('quick-payments.store') }}">
        @csrf
        <x-registration-honeypot />
        <input type="hidden" name="request_key" value="{{ old('request_key', $token) }}">
        <label for="payer_name"><span>Nombre</span><input class="form-control @error('payer_name') is-invalid @enderror" id="payer_name" name="payer_name" type="text" maxlength="150" autocomplete="name" value="{{ old('payer_name') }}" required @disabled(!$configured)></label>
        <label for="payer_email"><span>Correo electrónico</span><input class="form-control @error('payer_email') is-invalid @enderror" id="payer_email" name="payer_email" type="email" maxlength="254" autocomplete="email" value="{{ old('payer_email') }}" required @disabled(!$configured)></label>
        <label for="payment_concept"><span>Concepto del pago</span><input class="form-control @error('payment_concept') is-invalid @enderror" id="payment_concept" name="payment_concept" type="text" maxlength="500" value="{{ old('payment_concept') }}" placeholder="Ej.: Inicial de investigación genealógica" required @disabled(!$configured)></label>
        <label for="amount"><span>Importe (EUR)</span><input class="form-control @error('amount') is-invalid @enderror" id="amount" name="amount" type="number" inputmode="decimal" min="1" max="100000" step="0.01" value="{{ old('amount') }}" required aria-describedby="amount-hint" @disabled(!$configured)></label>
        <p class="text-muted small mb-0" id="amount-hint">Mínimo 1 EUR. Revisarás el importe antes de confirmar el pago.</p>
        <x-turnstile action="bank_checkout" />
        <button class="btn btn-primary btn-block" type="submit" @disabled(!$configured)>Continuar a Stripe</button>
    </form>
    <p class="text-muted small mt-3 mb-0">Los datos de tarjeta se introducen en la página de pago de Stripe.</p>
</div>
@stop
