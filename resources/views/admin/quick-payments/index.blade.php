@extends('adminlte::page')

@section('title', 'Banca Online 2026')

@section('content_header')
    <h1>Banca Online 2026 · Pagos</h1>
@stop

@section('content')
    @if(session('success'))
        <div class="alert alert-success" role="status">{{ session('success') }}</div>
    @endif
    @if(session('warning'))
        <div class="alert alert-warning" role="status">{{ session('warning') }}</div>
    @endif
    @if($errors->any())
        <div class="alert alert-danger" role="alert">{{ $errors->first() }}</div>
    @endif

    <div class="alert alert-info">
        Busca al representado y selecciona su presupuesto para aplicar un pago confirmado al saldo. La conciliación reutiliza el pago y su comprobante: no realiza otro cobro. Si el pago corresponde a otro concepto, puedes asociarlo solo al representado.
        <span class="d-block mt-1">Los pagos con tarjeta se asocian automáticamente cuando el correo y el documento identifican a un único representado. Las transferencias declaradas quedan pendientes de verificar su recepción y no generan comprobantes.</span>
    </div>
    <div class="mb-3"><a class="btn btn-outline-primary" href="{{ route('quick-payments.admin.export') }}"><i class="fas fa-download" aria-hidden="true"></i> Exportar pagos confirmados (CSV)</a></div>

    <div class="card">
        <div class="card-header"><h2 class="card-title">Buscar cliente para asociar</h2></div>
        <div class="card-body">
            <form method="GET" action="{{ route('quick-payments.admin.index') }}" class="form-row align-items-end">
                @if($canReviewTransfers)
                    <div class="form-group col-md-4 mb-md-0">
                        <label for="payment_method">Forma de pago</label>
                        <select id="payment_method" name="payment_method" class="form-control">
                            <option value="">Todos los registros</option>
                            <option value="stripe" @selected(request('payment_method') === 'stripe')>Tarjeta · pagos confirmados</option>
                            <option value="bank_transfer" @selected(request('payment_method') === 'bank_transfer')>Transferencias declaradas</option>
                        </select>
                    </div>
                @endif
                <div class="form-group {{ $canReviewTransfers ? 'col-md-4' : 'col-md-8' }} mb-md-0">
                    <label for="client_q">Nombre o correo electrónico</label>
                    <input id="client_q" name="client_q" type="search" class="form-control" value="{{ request('client_q') }}" maxlength="150" autocomplete="off">
                </div>
                <div class="form-group col-md-4 mb-0">
                    <button class="btn btn-primary" type="submit"><i class="fas fa-search" aria-hidden="true"></i> Buscar</button>
                    @if(request('client_q'))
                        <a class="btn btn-outline-secondary" href="{{ route('quick-payments.admin.index') }}">Limpiar</a>
                    @endif
                </div>
            </form>
            @if(request('client_q') && $clients->isEmpty())
                <p class="text-muted mt-3 mb-0">No se encontraron clientes para esta búsqueda.</p>
            @elseif(request('client_q'))
                <p class="text-muted mt-3 mb-0">Se muestran {{ $clients->count() }} resultado(s). La selección se aplica en el pago confirmado correspondiente.</p>
            @endif
        </div>
    </div>

    <div class="card">
        <div class="card-header"><h2 class="card-title">Registro de pagos</h2></div>
        <div class="card-body table-responsive p-0">
            <table class="table table-hover table-striped mb-0">
                <thead>
                    <tr>
                        <th scope="col">Pago</th>
                        <th scope="col">Pagador</th>
                        <th scope="col">Concepto indicado</th><th scope="col">Importe</th>
                        <th scope="col">Estado</th>
                        <th scope="col">Aviso al equipo</th>
                        <th scope="col">Cliente asociado</th>
                        <th scope="col">Asociación manual</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse($payments as $payment)
                        <tr>
                            <td><code>{{ $payment->uuid }}</code>
                                @if($payment->isBankTransfer())<small class="d-block text-muted">Transferencia bancaria</small>
                                @else<small class="d-block text-muted">Stripe: {{ $payment->payment_intent_id }}</small>@endif
                            </td>
                            <td>
                                <strong>{{ $payment->payer_name }}</strong><br>
                                <span class="text-muted">{{ $payment->payer_email }}</span>
                            </td>
                            <td>
                                {{ $payment->payment_concept ?: 'Pendiente de confirmar' }}
                                @if(data_get($payment->payment_details, 'service_label'))<small class="d-block text-muted">Servicio: {{ data_get($payment->payment_details, 'service_label') }}</small>@endif
                                @if(data_get($payment->payment_details, 'payment_kind'))<small class="d-block">{{ ['full' => 'Pago completo', 'deposit' => 'Inicial', 'installment' => 'Abono o cuota'][data_get($payment->payment_details, 'payment_kind')] ?? 'Otro pago' }}</small>@endif
                                @if(data_get($payment->payment_details, 'quote_reference'))<small class="d-block">Referencia: {{ data_get($payment->payment_details, 'quote_reference') }}</small>@endif
                                @if($payment->isBankTransfer())
                                    <details class="mt-2">
                                        <summary>Datos de la transferencia y recibo</summary>
                                        <div class="small mt-2">
                                            <strong>Documento del depositante:</strong> {{ data_get($payment->payment_details, 'payer_document') }}<br>
                                            <strong>Fecha indicada:</strong> {{ data_get($payment->payment_details, 'bank_transfer.paid_on') }}<br>
                                            <strong>Banco:</strong> {{ data_get($payment->payment_details, 'bank_transfer.bank') }}<br>
                                            <strong>Número de recibo:</strong> {{ data_get($payment->payment_details, 'bank_transfer.reference') }}
                                            @if(data_get($payment->payment_details, 'bank_transfer.notes'))<p class="mt-2" style="white-space:pre-line;">{{ data_get($payment->payment_details, 'bank_transfer.notes') }}</p>@endif
                                            <a class="btn btn-sm btn-outline-primary mt-2" href="{{ route('quick-payments.admin.transfer-receipt', $payment) }}">Descargar recibo adjunto</a>
                                        </div>
                                    </details>
                                @endif
                            </td><td class="text-nowrap">{{ format_money($payment->amount_minor / 100, 2, ',', '.') }} {{ strtoupper($payment->currency) }}</td>
                            <td>
                                @if($payment->isBankTransfer())
                                    <span class="badge badge-warning">Declarada · pendiente de verificar</span>
                                    <div class="small text-muted mt-1">Declarada {{ $payment->created_at?->format('d/m/Y H:i') }}</div>
                                @elseif($payment->status === 'paid')
                                    <span class="badge badge-success">{{ $payment->stripe_mode === 'live' ? 'Confirmado' : 'Prueba · sin cobro real' }}</span>
                                    @if($payment->paid_at)<div class="small text-muted mt-1">{{ $payment->paid_at->format('d/m/Y H:i') }}</div>@endif
                                @elseif($payment->status === 'pending')
                                    <span class="badge badge-warning">Pendiente</span>
                                @else
                                    <span class="badge badge-secondary">{{ ucfirst($payment->status) }}</span>
                                @endif
                            </td>
                            <td>
                                @if($payment->notification_sent_at)
                                    <span class="badge badge-success">Aviso enviado</span>
                                    <small class="d-block text-muted">{{ $payment->notification_sent_at->timezone('America/Caracas')->format('d/m/Y H:i') }}</small>
                                @elseif($payment->notification_failed)
                                    <span class="badge badge-warning">Aviso fallido · reintento pendiente</span>
                                @else
                                    <span class="badge badge-secondary">Aviso pendiente</span>
                                @endif
                                @php
                                    $mondayReceipt = $payment->invoice?->compras->firstWhere('source', 'quick_payment');
                                    $mondayStatus = data_get($mondayReceipt?->metadata, 'crm_payment_sync.providers.monday.status');
                                @endphp
                                @if($mondayStatus)
                                    <small class="d-block mt-2">Monday: {{ ['pending' => 'Pendiente', 'processing' => 'Procesando', 'retry' => 'Reintento pendiente', 'review' => 'Requiere revisión', 'synced' => 'Sincronizado'][$mondayStatus] ?? 'Pendiente' }}</small>
                                @endif
                            </td>
                            <td>
                                @if(data_get($payment->payment_details, 'beneficiary_name') && ($payment->matchedClient || app(\App\Services\ClientRestrictionService::class)->canReview(auth()->user())))
                                    <div class="mb-2"><strong>Beneficiario indicado:</strong> {{ data_get($payment->payment_details, 'beneficiary_name') }}<small class="d-block text-muted">{{ data_get($payment->payment_details, 'beneficiary_email') }}</small></div>
                                @endif
                                @if(!$payment->isBankTransfer() && $payment->reconciliation_status === 'needs_review')<span class="badge badge-warning">Revisar beneficiario o concepto</span>@endif
                                @if($payment->reconciliation_status === 'failed')<span class="badge badge-warning">Registro COS pendiente de reintento</span>@endif
                                @if(data_get($payment->payment_details, 'beneficiary_type') === 'group')
                                    <strong>Pago repartido entre varias personas</strong>
                                @elseif($payment->matched_client_id)
                                    <strong>{{ $payment->matchedClient?->name ?? 'Cliente asociado' }}</strong>
                                    @if($payment->matched_at)<div class="small text-muted">Asociado {{ $payment->matched_at->format('d/m/Y H:i') }}</div>@endif
                                @else
                                    <span class="text-muted">Sin asociar</span>
                                @endif
                            </td>
                            <td style="min-width: 270px">
                                @if($payment->isBankTransfer())
                                    <p class="small text-muted">Recepción pendiente de verificar. Esta declaración no permite emitir un comprobante.</p>
                                    @if(data_get($payment->payment_details, 'beneficiary_type') === 'group')
                                        @foreach(data_get($payment->payment_details, 'beneficiaries', []) as $person)
                                            <div class="small border-bottom pb-2 mb-2">
                                                <strong>{{ data_get($person, 'name') }}</strong><br>
                                                {{ data_get($person, 'email') }}<br>
                                                Documento: {{ data_get($person, 'passport') }}<br>
                                                {{ \App\Services\StripeMoney::display((int) data_get($person, 'amount_minor'), $payment->currency) }} · Fase: {{ data_get($person, 'process_phase') ?: 'N/A' }}
                                            </div>
                                        @endforeach
                                    @else
                                        <small>Documento del beneficiario: {{ data_get($payment->payment_details, 'beneficiary_passport') }}<br>
                                            Fase: {{ data_get($payment->payment_details, 'process_phase') ?: 'N/A' }}</small>
                                    @endif
                                @elseif(data_get($payment->payment_details, 'beneficiary_type') === 'group')
                                    @if(app(\App\Services\ClientRestrictionService::class)->canReview(auth()->user()) && \Illuminate\Support\Facades\Schema::hasTable('quick_payment_allocations'))
                                        @foreach($payment->allocations as $allocation)
                                            <div class="border rounded p-2 mb-2">
                                                <strong>{{ data_get($allocation->beneficiary_details, 'name') }}</strong>
                                                <small class="d-block">{{ data_get($allocation->beneficiary_details, 'email') }}</small>
                                                <span>{{ format_money($allocation->amount_minor / 100, 2, ',', '.') }} EUR</span>
                                                @php($allocationMonday = data_get($allocation->invoice?->compras->firstWhere('source', 'quick_payment')?->metadata, 'crm_payment_sync.providers.monday.status'))
                                                @if($allocationMonday)<small class="d-block">Monday: {{ ['pending' => 'Pendiente', 'synced' => 'Sincronizado', 'review' => 'Revisión', 'retry' => 'Reintento', 'processing' => 'Procesando'][$allocationMonday] ?? 'Pendiente' }}</small>@endif
                                                @if($allocation->factura_id)
                                                    <small class="d-block text-success">Comprobante {{ $allocation->factura_id }} · {{ $allocation->matchedClient?->name ?: 'Representado asociado' }}</small>
                                                    @can('crud.comprobantes.index')<a class="btn btn-sm btn-outline-primary mt-1" href="{{ route('viewcomprobante', $allocation->factura_id) }}">Ver comprobante</a>@endcan
                                                @elseif($clients->isNotEmpty() && $payment->stripe_mode === 'live')
                                                    <form method="POST" action="{{ route('quick-payments.admin.allocation', [$payment, $allocation]) }}" class="mt-2">
                                                        @csrf
                                                        <label class="small" for="allocation-client-{{ $allocation->id }}">Representado para esta asignación</label>
                                                        <select id="allocation-client-{{ $allocation->id }}" name="client_id" class="form-control form-control-sm mb-2" required>
                                                            <option value="">Selecciona un cliente</option>
                                                            @foreach($clients as $client)<option value="{{ $client->id }}">{{ $client->name }} · {{ $client->email }}</option>@endforeach
                                                        </select>
                                                        <label class="small" for="allocation-note-{{ $allocation->id }}">Motivo de la asociación</label>
                                                        <input id="allocation-note-{{ $allocation->id }}" name="note" class="form-control form-control-sm mb-2" maxlength="1000" required>
                                                        <button class="btn btn-sm btn-primary" type="submit">Registrar esta asignación</button>
                                                    </form>
                                                @else
                                                    <small class="d-block text-warning">Pendiente de asociar. Busca al representado para continuar.</small>
                                                @endif
                                            </div>
                                        @endforeach
                                    @else
                                        <small class="text-muted">La revisión del reparto requiere autorización de Administración.</small>
                                    @endif
                                @elseif($payment->status === 'paid' && $payment->stripe_mode === 'live' && ! $payment->factura_id)
                                    @if($clients->isNotEmpty())
                                        <form method="POST" action="{{ route('quick-payments.admin.match', $payment->id) }}" data-quick-payment-match>
                                            @csrf
                                            <label for="concept-{{ $payment->id }}">Concepto para la factura</label><input class="form-control form-control-sm mb-2" id="concept-{{ $payment->id }}" name="payment_concept" maxlength="500" required value="{{ $payment->payment_concept }}">
                                            <label class="sr-only" for="client-{{ $payment->id }}">Cliente para {{ $payment->payer_name }}</label>
                                            <select id="client-{{ $payment->id }}" class="form-control form-control-sm mb-2" name="client_id" data-quick-client required>
                                                <option value="">Selecciona un cliente</option>
                                                @foreach($clients as $client)
                                                    <option value="{{ $client->id }}">{{ $client->name }} — {{ $client->email }}</option>
                                                @endforeach
                                            </select>
                                            @if($canLinkQuotes)
                                                <label for="quote-{{ $payment->id }}">Presupuesto del representado (opcional)</label>
                                                <select id="quote-{{ $payment->id }}" class="form-control form-control-sm mb-2" name="quote_id" data-quick-quote>
                                                    <option value="">Solo vincular al representado</option>
                                                    @foreach($quoteOptions as $quoteOption)<option value="{{ $quoteOption['id'] }}" data-client-id="{{ $quoteOption['client_id'] }}">{{ $quoteOption['client_name'] }} · {{ $quoteOption['number'] }} · saldo {{ format_money($quoteOption['balance']/100,2,',','.') }} EUR</option>@endforeach
                                                </select>
                                            @endif
                                            <label class="sr-only" for="note-{{ $payment->id }}">Nota de conciliación (obligatoria)</label>
                                            <textarea id="note-{{ $payment->id }}" class="form-control form-control-sm mb-2" name="note" required rows="2" maxlength="1000" placeholder="Nota de conciliación (obligatoria)"></textarea>
                                            <button class="btn btn-sm btn-primary" type="submit">Conciliar pago</button>
                                        </form>
                                    @else
                                        <span class="text-muted">Busca un cliente para habilitar la asociación.</span>
                                    @endif
                                @elseif($payment->status !== 'paid')
                                    <span class="text-muted">Disponible cuando el pago esté confirmado.</span>
                                @else
                                    @if($payment->factura_id)
                                        <span class="text-muted">Factura generada en el COS.</span>
                                        @can('crud.comprobantes.index')<a class="btn btn-sm btn-outline-primary mt-1" href="{{ route('viewcomprobante',$payment->factura_id) }}">Ver factura</a>@endcan
                                        @if($payment->matchedClient)
                                            @can('crud.users.index')<a class="btn btn-sm btn-outline-secondary mt-1" href="{{ route('crud.users.edit',$payment->matched_client_id) }}">Abrir COS</a>
                                            @endcan
                                        @endif
                                        @if($canLinkQuotes && $payment->matchedClient)
                                            @if($payment->quotePayment)
                                                <p class="small text-success mt-2 mb-0">Aplicado al presupuesto {{ $payment->quotePayment->quote?->quote_number ?? 'registrado' }}.</p>
                                            @else
                                                @php($clientQuotes=$quoteOptions->where('client_id',$payment->matched_client_id))
                                                @if($clientQuotes->isNotEmpty())
                                                    <form method="POST" action="{{ route('quick-payments.admin.quote',$payment->id) }}" class="mt-2">@csrf
                                                        <label for="existing-quote-{{ $payment->id }}">Aplicar al presupuesto</label>
                                                        <select id="existing-quote-{{ $payment->id }}" name="quote_id" class="form-control form-control-sm mb-2" required><option value="">Selecciona un presupuesto</option>@foreach($clientQuotes as $quoteOption)<option value="{{ $quoteOption['id'] }}">{{ $quoteOption['number'] }} · saldo {{ format_money($quoteOption['balance']/100,2,',','.') }} EUR</option>@endforeach</select>
                                                        <button class="btn btn-sm btn-outline-primary" type="submit">Aplicar al saldo</button>
                                                    </form>
                                                @else<p class="small text-muted mt-2 mb-0">Este representado no tiene presupuestos enviados con saldo disponible.</p>@endif
                                            @endif
                                        @endif
                                    @else<span class="text-muted">Los pagos de prueba no generan facturas.</span>@endif
                                @endif
                            </td>
                        </tr>
                    @empty
                        <tr><td colspan="8" class="text-center text-muted p-4">Todavía no hay pagos rápidos.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        @if(method_exists($payments, 'links'))
            <div class="card-footer">{{ $payments->withQueryString()->links() }}</div>
        @endif
    </div>
@stop

@section('css')
    <link rel="stylesheet" href="{{ asset('css/sefar.css') }}">
@stop

@section('js')
<script>
document.querySelectorAll('[data-quick-payment-match]').forEach(form => {
    const client=form.querySelector('[data-quick-client]'), quote=form.querySelector('[data-quick-quote]');
    if (!client || !quote) return;
    const filter=()=>{
        for (const option of quote.options) {
            if (!option.value) continue;
            const available=client.value!=='' && option.dataset.clientId===client.value;
            option.disabled=!available; option.hidden=!available;
        }
        if (quote.selectedOptions[0]?.disabled) quote.value='';
    };
    client.addEventListener('change',filter); filter();
});
</script>
@stop
