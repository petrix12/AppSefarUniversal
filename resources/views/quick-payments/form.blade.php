@extends('crm.quotes.layouts.public')
@section('title', 'Banca Online 2026')
@section('public_brand_title', 'Banca Online 2026')
@section('css')
<style>
.quick-payment-shell{--payment-field-gap:clamp(1rem,2vw,1.25rem);max-width:680px;margin-inline:auto}
.quick-payment-shell [hidden]{display:none!important}
/* Keep the same single-column flow and field spacing on mobile and desktop. */
.quick-payment-shell .payment-fields{display:grid;gap:var(--payment-field-gap);min-width:0}
.quick-payment-shell .payment-field{display:grid;gap:.4rem;min-width:0}
.quick-payment-shell .payment-field>p{margin:0}
.quick-payment-shell .sefar-form label{min-width:0;gap:.45rem}
.quick-payment-shell .sefar-form .form-control{min-width:0;min-height:46px;height:auto;padding:.7rem .8rem;font-size:1rem;line-height:1.4;border:1px solid #cbd5dc;border-radius:var(--sefar-radius);color:var(--sefar-text)}
.quick-payment-shell .sefar-form .form-control.is-invalid{border-color:var(--sefar-danger)}
.quick-payment-shell .payment-beneficiaries{padding:clamp(1rem,2.5vw,1.25rem)}
.quick-payment-shell .payment-recipient{border:1px solid #dce5e9;border-radius:8px;padding:1rem}
.quick-payment-shell .payment-secure-note{background:#f2f7f8;border:1px solid #dce5e9;border-radius:8px;padding:.8rem 1rem;font-size:.9rem}
.quick-payment-shell .payment-wallets{margin-block:1.25rem;padding-block:1rem;border-block:1px solid #dce5e9}
.quick-payment-shell .payment-wallets h3{margin-bottom:.75rem}
.quick-payment-shell .payment-summary{overflow-wrap:anywhere}
.quick-payment-shell .payment-actions{display:flex;flex-wrap:wrap;gap:.7rem;margin-top:1rem}
.quick-payment-shell .btn{min-height:44px;white-space:normal}
</style>
@stop
@section('content')
<div class="quick-payment-shell sefar-card">
    <div class="sefar-card-header"><div><h1>Realizar un pago</h1><p>Indica quién paga, para quién es el pago y el servicio correspondiente.</p></div></div>
    @if(! $configured && ! ($bankTransferConfigured ?? false))<div class="alert alert-warning" role="status">El pago no está disponible en este momento. Inténtalo más tarde.</div>@endif
    @if($errors->any())<div class="alert alert-danger" role="alert">{{ $errors->first() }}</div>@endif
    <div id="payment-errors" class="alert alert-danger" role="alert" tabindex="-1" hidden></div>
    <noscript><div class="alert alert-warning">Activa JavaScript para utilizar este formulario de forma segura.</div></noscript>
    <form id="quick-payment-form" data-stripe-key="{{ $stripeKey ?? '' }}" data-configured="{{ $configured ? '1' : '0' }}" data-bank-transfer-configured="{{ ($bankTransferConfigured ?? false) ? '1' : '0' }}" class="sefar-form" method="POST" enctype="multipart/form-data" action="{{ route('quick-payments.store') }}">
        @csrf
        <x-registration-honeypot />
        <fieldset class="payment-field border-0 p-0 m-0" aria-describedby="payment-method-hint">
            <legend class="h6">Método de pago</legend>
            <label for="payment_method"><span>Elige cómo realizarás el pago</span>
                <select id="payment_method" name="payment_method" class="form-control" required @disabled(! $configured && ! ($bankTransferConfigured ?? false))>
                    @if($configured)<option value="stripe" @selected(old('payment_method', 'stripe') === 'stripe')>PAGO CON TARJETA DE DEBITO/CREDITO</option>@endif
                    @if($bankTransferConfigured ?? false)<option value="bank_transfer" @selected(old('payment_method', $configured ? 'stripe' : 'bank_transfer') === 'bank_transfer')>Transferencia bancaria</option>@endif
                </select>
            </label>
            <p id="payment-method-hint" class="small text-muted mb-0">Elige tarjeta o declara una transferencia ya realizada.</p>
        </fieldset>
        <input type="hidden" name="checkout_ui" value="elements" data-stripe-only>
        <fieldset id="payment-details-fields" class="border-0 p-0 m-0" @disabled(! $configured && ! ($bankTransferConfigured ?? false))>
        <fieldset id="card-details-fields" class="payment-fields border-0 p-0 m-0" @disabled(! $configured && !($bankTransferConfigured ?? false))>
        <input type="hidden" name="form_version" value="2">
        <input type="hidden" name="request_key" value="{{ old('request_key', $token) }}">
        <label for="payer_name"><span>Nombre de quien realiza el pago</span><input class="form-control @error('payer_name') is-invalid @enderror" id="payer_name" name="payer_name" type="text" maxlength="150" autocomplete="name" value="{{ old('payer_name') }}" required @disabled(!$configured && !($bankTransferConfigured ?? false))></label>
        <div class="payment-field">
        <label for="payer_email"><span>Correo de quien realiza el pago</span><input class="form-control @error('payer_email') is-invalid @enderror" id="payer_email" name="payer_email" type="email" maxlength="254" autocomplete="email" value="{{ old('payer_email') }}" required aria-describedby="payer-email-hint" @disabled(!$configured && !($bankTransferConfigured ?? false))></label>
        <p id="payer-email-hint" class="small text-muted mb-0">Puedes pagar con cualquier correo válido, aunque no esté registrado en el COS. No necesitas verificarlo para realizar el pago.</p>
        </div>
        <label for="payer_document"><span>Documento de quien realiza el pago</span><input class="form-control @error('payer_document') is-invalid @enderror" id="payer_document" name="payer_document" type="text" maxlength="100" value="{{ old('payer_document') }}" required @disabled(!$configured && !($bankTransferConfigured ?? false))></label>
        <fieldset class="payment-fields payment-beneficiaries border rounded">
            <legend class="h6 px-1" style="width:auto">¿Para quién es este pago?</legend>
            <label for="beneficiary_type"><span>Persona beneficiaria</span>
                <select id="beneficiary_type" name="beneficiary_type" class="form-control" required @disabled(!$configured && !($bankTransferConfigured ?? false))>
                    <option value="self" @selected(old('beneficiary_type', 'self') === 'self')>Estoy pagando para mí</option>
                    <option value="other" @selected(old('beneficiary_type') === 'other')>Estoy pagando para otra persona</option>
                    @if($groupsEnabled ?? false)<option value="group" @selected(old('beneficiary_type') === 'group')>Estoy pagando para varias personas</option>@endif
                </select>
            </label>
            <div id="beneficiary-other-fields" class="payment-fields">
                <label for="beneficiary_name"><span>Nombre completo del beneficiario</span><input id="beneficiary_name" name="beneficiary_name" class="form-control" maxlength="150" value="{{ old('beneficiary_name') }}" @disabled(!$configured && !($bankTransferConfigured ?? false))></label>
                <label for="beneficiary_email"><span>Correo del beneficiario</span><input id="beneficiary_email" name="beneficiary_email" class="form-control" type="email" maxlength="254" value="{{ old('beneficiary_email') }}" @disabled(!$configured && !($bankTransferConfigured ?? false))></label>
            </div>
            <div id="beneficiary-single-document" class="payment-field">
            <label for="beneficiary_passport"><span>Pasaporte o documento del beneficiario</span><input id="beneficiary_passport" name="beneficiary_passport" class="form-control" maxlength="100" value="{{ old('beneficiary_passport') }}" required @disabled(!$configured && !($bankTransferConfigured ?? false)) aria-describedby="beneficiary-hint"></label>
            <p id="beneficiary-hint" class="small text-muted mb-0">Indica el documento con el que se registró el beneficiario o su documento actual. Puedes pagar con un correo distinto al registrado; si los datos no coinciden, Administración revisará la asociación del pago. Si pagas por varias personas, selecciona esa opción e indica cuánto corresponde a cada una.</p>
            </div>
            <div id="beneficiary-group-fields" hidden>
                <p class="small text-muted">Indica los datos registrados en la App y el importe de cada persona. La suma debe coincidir con el total.</p>
                <div id="payment-recipients" class="payment-fields mb-3"></div>
                <button id="add-payment-recipient" class="btn btn-outline-primary btn-sm" type="button">Añadir persona</button>
                <p id="allocation-total" class="small mt-2 mb-0" aria-live="polite"></p>
            </div>
        </fieldset>
        <label for="service_label"><span>Servicio que estás pagando</span><input id="service_label" name="service_label" class="form-control" maxlength="150" placeholder="Ej.: Auditoría de expediente" value="{{ old('service_label', $serviceHint ?? '') }}" required @disabled(!$configured && !($bankTransferConfigured ?? false))></label>
        <label for="payment_kind"><span>Tipo de pago</span><select id="payment_kind" name="payment_kind" class="form-control" required @disabled(!$configured && !($bankTransferConfigured ?? false))>
            <option value="">Selecciona una opción</option>
            @foreach(['full' => 'Pago completo', 'deposit' => 'Inicial', 'installment' => 'Abono o cuota'] as $value => $label)
                <option value="{{ $value }}" @selected(old('payment_kind') === $value)>{{ $label }}</option>
            @endforeach
        </select></label>
        <div class="payment-field">
        <label for="amount"><span>Importe (EUR)</span><input class="form-control @error('amount') is-invalid @enderror" id="amount" name="amount" type="number" inputmode="decimal" min="1" max="100000" step="0.01" value="{{ old('amount') }}" required aria-describedby="amount-hint" @disabled(!$configured && !($bankTransferConfigured ?? false))></label>
        <p class="text-muted small mb-0" id="amount-hint">Mínimo 1 EUR. Revisarás el importe antes de confirmar el pago.</p>
        </div>
        <x-turnstile action="bank_checkout" />
        </fieldset>
        </fieldset>
        <fieldset id="transfer-details-fields" class="payment-fields border-0 p-0 mt-3" @disabled(! ($bankTransferConfigured ?? false) || old('payment_method', $configured ? 'stripe' : 'bank_transfer') !== 'bank_transfer') @if(old('payment_method', $configured ? 'stripe' : 'bank_transfer') !== 'bank_transfer') hidden @endif>
            <div class="alert alert-info" role="note">Solo declara una transferencia ya realizada en EUR. Contabilidad verificará su recepción.</div>
            <label for="transfer_paid_on"><span>Fecha en que realizaste la transferencia</span><input id="transfer_paid_on" name="transfer_paid_on" class="form-control" type="date" max="{{ now()->toDateString() }}" value="{{ old('transfer_paid_on') }}" required></label>
            <label for="transfer_bank"><span>Nombre del banco desde el que transferiste</span><input id="transfer_bank" name="transfer_bank" class="form-control" type="text" maxlength="150" value="{{ old('transfer_bank') }}" required></label>
            <input type="hidden" name="currency" value="EUR">
            <label for="transfer_reference"><span>Referencia de la transferencia</span><input id="transfer_reference" name="transfer_reference" class="form-control" type="text" maxlength="150" value="{{ old('transfer_reference') }}" required></label>
            <div class="payment-field">
            <label for="transfer_receipt"><span>Comprobante de la transferencia</span><input id="transfer_receipt" name="transfer_receipt" class="form-control" type="file" accept=".pdf,.jpg,.jpeg,.png,.gif,.doc" required aria-describedby="transfer-receipt-hint"></label>
            <p id="transfer-receipt-hint" class="small text-muted">PDF, JPG, JPEG, PNG, GIF o DOC. Máximo 5 MB.</p>
            </div>
            <label for="transfer_notes"><span>Notas (opcional)</span><textarea id="transfer_notes" name="transfer_notes" class="form-control" maxlength="3000" rows="3">{{ old('transfer_notes') }}</textarea></label>
        </fieldset>
        <button id="prepare-card-payment" class="btn btn-primary btn-block" type="submit" disabled @if(old('payment_method', $configured ? 'stripe' : 'bank_transfer') !== 'stripe') hidden @endif>Continuar al pago seguro</button>
        <button id="declare-bank-transfer" class="btn btn-primary btn-block" type="submit" @disabled(! ($bankTransferConfigured ?? false) || old('payment_method', $configured ? 'stripe' : 'bank_transfer') !== 'bank_transfer') @if(old('payment_method', $configured ? 'stripe' : 'bank_transfer') !== 'bank_transfer') hidden @endif>Declarar transferencia</button>
    </form>
    <section id="card-payment-section" aria-labelledby="card-payment-title" hidden>
        <h2 id="card-payment-title" class="h5 mt-3">Pago seguro con tarjeta</h2>
        <div id="card-payment-summary" class="payment-summary mb-3"></div>
        <p class="payment-secure-note">Stripe protege y procesa tu tarjeta. Solo conservamos sus últimos cuatro dígitos como referencia del pago.</p>
        <div class="payment-wallets" aria-labelledby="stripe-wallet-title">
            <h3 id="stripe-wallet-title" class="h6">Apple Pay y Google Pay</h3>
            <p id="stripe-wallet-status" class="small text-muted mb-0" role="status" aria-live="polite">Comprobando disponibilidad…</p>
            <div id="stripe-express-checkout-element" hidden></div>
        </div>
        <h3 class="h6">Titular y dirección de facturación</h3>
        <div id="stripe-billing-address-element" class="mb-3"></div>
        <div id="stripe-payment-element"></div>
        <div id="card-payment-message" class="mt-3" role="status" aria-live="polite"></div>
        <div class="payment-actions">
            <button id="confirm-card-payment" class="btn btn-primary flex-grow-1" type="button" disabled>Pagar</button>
            <button id="edit-card-payment" class="btn btn-outline-secondary" type="button">Cambiar datos</button>
            <button id="check-card-payment" class="btn btn-outline-primary" type="button" hidden>Comprobar estado</button>
        </div>
    </section>
    <section id="card-payment-success" class="alert alert-success mt-3" role="status" aria-live="polite" hidden>
        <h2 class="h5">Pago confirmado</h2>
        <p id="confirmed-payment-summary" class="mb-0"></p>
    </section>
    <p id="card-payment-security-hint" class="text-muted small mt-3 mb-0">Paga aquí sin volver a escribir tus datos. Tu banco puede solicitar una verificación de seguridad.</p>
</div>
@stop

@section('js')
@if($configured)
<script src="https://js.stripe.com/endive/stripe.js"></script>
@endif
<script src="{{ asset('js/quick-payment-elements.js') }}?v={{ filemtime(public_path('js/quick-payment-elements.js')) }}" defer></script>
@stop
