@extends('crm.quotes.layouts.public')
@section('title', 'Banca Online 2026')
@section('public_brand_title', 'Banca Online 2026')
@section('css')
<style>.quick-payment-shell{max-width:640px;margin-inline:auto}</style>
@stop
@section('content')
<div class="quick-payment-shell sefar-card">
    <div class="sefar-card-header"><div><h1>Realizar un pago</h1><p>Indica quién paga, para quién es el pago y el servicio correspondiente.</p></div></div>
    @if(! $configured)<div class="alert alert-warning" role="status">El pago en línea no está disponible en este momento. Inténtalo más tarde.</div>@endif
    @if($errors->any())<div class="alert alert-danger" role="alert">{{ $errors->first() }}</div>@endif
    <form class="sefar-form" method="POST" action="{{ route('quick-payments.store') }}">
        @csrf
        <x-registration-honeypot />
        <input type="hidden" name="form_version" value="2">
        <input type="hidden" name="request_key" value="{{ old('request_key', $token) }}">
        <label for="payer_name"><span>Nombre de quien realiza el pago</span><input class="form-control @error('payer_name') is-invalid @enderror" id="payer_name" name="payer_name" type="text" maxlength="150" autocomplete="name" value="{{ old('payer_name') }}" required @disabled(!$configured)></label>
        <label for="payer_email"><span>Correo de quien realiza el pago</span><input class="form-control @error('payer_email') is-invalid @enderror" id="payer_email" name="payer_email" type="email" maxlength="254" autocomplete="email" value="{{ old('payer_email') }}" required @disabled(!$configured)></label>
        <fieldset class="border rounded p-3">
            <legend class="h6 px-1" style="width:auto">¿Para quién es este pago?</legend>
            <label for="beneficiary_type"><span>Persona beneficiaria</span>
                <select id="beneficiary_type" name="beneficiary_type" class="form-control" required @disabled(!$configured)>
                    <option value="self" @selected(old('beneficiary_type', 'self') === 'self')>Estoy pagando para mí</option>
                    <option value="other" @selected(old('beneficiary_type') === 'other')>Estoy pagando para otra persona</option>
                </select>
            </label>
            <div id="beneficiary-other-fields">
                <label for="beneficiary_name"><span>Nombre completo del beneficiario</span><input id="beneficiary_name" name="beneficiary_name" class="form-control" maxlength="150" value="{{ old('beneficiary_name') }}" @disabled(!$configured)></label>
                <label for="beneficiary_email"><span>Correo del beneficiario en la App</span><input id="beneficiary_email" name="beneficiary_email" class="form-control" type="email" maxlength="254" value="{{ old('beneficiary_email') }}" @disabled(!$configured)></label>
            </div>
            <label for="beneficiary_passport"><span>Pasaporte o documento del beneficiario registrado en la App</span><input id="beneficiary_passport" name="beneficiary_passport" class="form-control" maxlength="100" value="{{ old('beneficiary_passport') }}" required @disabled(!$configured) aria-describedby="beneficiary-hint"></label>
            <p id="beneficiary-hint" class="small text-muted mb-0">Usa los datos del representado que recibe el servicio. Si pagas por varios familiares, realiza un pago separado por cada persona.</p>
        </fieldset>
        <label for="service_label"><span>Servicio que estás pagando</span><input id="service_label" name="service_label" class="form-control" maxlength="150" placeholder="Ej.: Auditoría de expediente" value="{{ old('service_label', $serviceHint ?? '') }}" required @disabled(!$configured)></label>
        <label for="payment_kind"><span>Tipo de pago</span><select id="payment_kind" name="payment_kind" class="form-control" required @disabled(!$configured)>
            <option value="">Selecciona una opción</option>
            @foreach(['full' => 'Pago completo', 'deposit' => 'Inicial', 'installment' => 'Abono o cuota'] as $value => $label)
                <option value="{{ $value }}" @selected(old('payment_kind') === $value)>{{ $label }}</option>
            @endforeach
        </select></label>
        <label for="quote_reference"><span>Número de cotización o referencia (opcional)</span><input id="quote_reference" name="quote_reference" class="form-control" maxlength="100" value="{{ old('quote_reference') }}" @disabled(!$configured)></label>
        <label for="payment_concept"><span>Concepto del pago y detalle del abono</span><input class="form-control @error('payment_concept') is-invalid @enderror" id="payment_concept" name="payment_concept" type="text" maxlength="500" value="{{ old('payment_concept') }}" placeholder="Ej.: Inicial de investigación genealógica" required @disabled(!$configured)></label>
        <label for="amount"><span>Importe (EUR)</span><input class="form-control @error('amount') is-invalid @enderror" id="amount" name="amount" type="number" inputmode="decimal" min="1" max="100000" step="0.01" value="{{ old('amount') }}" required aria-describedby="amount-hint" @disabled(!$configured)></label>
        <p class="text-muted small mb-0" id="amount-hint">Mínimo 1 EUR. Revisarás el importe antes de confirmar el pago.</p>
        <x-turnstile action="bank_checkout" />
        <button class="btn btn-primary btn-block" type="submit" @disabled(!$configured)>Continuar a Stripe</button>
    </form>
    <p class="text-muted small mt-3 mb-0">Los datos de tarjeta se introducen en la página de pago de Stripe.</p>
</div>
@stop

@section('js')
<script>
(function () {
    const kind = document.getElementById('beneficiary_type');
    const fields = document.getElementById('beneficiary-other-fields');
    function updateBeneficiary() {
        const other = kind.value === 'other';
        fields.hidden = !other;
        fields.querySelectorAll('input').forEach(input => { input.required = other; input.disabled = !other || kind.disabled; });
    }
    kind.addEventListener('change', updateBeneficiary);
    updateBeneficiary();
})();
</script>
@stop
