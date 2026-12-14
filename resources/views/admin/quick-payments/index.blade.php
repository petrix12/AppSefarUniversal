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
        Los pagos aparecen como confirmados solo después de recibir confirmación de Stripe. La conciliación revisa el concepto, vincula el representado y genera su factura en el COS. El pago rápido no se clasifica como sobrepago ni se asigna automáticamente a fases o negocios.
    </div>

    <div class="card">
        <div class="card-header"><h2 class="card-title">Buscar cliente para asociar</h2></div>
        <div class="card-body">
            <form method="GET" action="{{ route('quick-payments.admin.index') }}" class="form-row align-items-end">
                <div class="form-group col-md-8 mb-md-0">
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
                        <th scope="col">Cliente asociado</th>
                        <th scope="col">Asociación manual</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse($payments as $payment)
                        <tr>
                            <td><code>{{ $payment->uuid }}</code><small class="d-block text-muted">Stripe: {{ $payment->payment_intent_id }}</small></td>
                            <td>
                                <strong>{{ $payment->payer_name }}</strong><br>
                                <span class="text-muted">{{ $payment->payer_email }}</span>
                            </td>
                            <td>{{ $payment->payment_concept ?: 'Pendiente de confirmar' }}</td><td class="text-nowrap">{{ number_format($payment->amount_minor / 100, 2, '.', ',') }} {{ strtoupper($payment->currency) }}</td>
                            <td>
                                @if($payment->status === 'paid')
                                    <span class="badge badge-success">{{ $payment->stripe_mode === 'live' ? 'Confirmado' : 'Prueba · sin cobro real' }}</span>
                                    @if($payment->paid_at)<div class="small text-muted mt-1">{{ $payment->paid_at->format('d/m/Y H:i') }}</div>@endif
                                @elseif($payment->status === 'pending')
                                    <span class="badge badge-warning">Pendiente</span>
                                @else
                                    <span class="badge badge-secondary">{{ ucfirst($payment->status) }}</span>
                                @endif
                            </td>
                            <td>
                                @if($payment->matched_client_id)
                                    <strong>{{ $payment->matchedClient?->name ?? 'Cliente asociado' }}</strong>
                                    @if($payment->matched_at)<div class="small text-muted">Asociado {{ $payment->matched_at->format('d/m/Y H:i') }}</div>@endif
                                @else
                                    <span class="text-muted">Sin asociar</span>
                                @endif
                            </td>
                            <td style="min-width: 270px">
                                @if($payment->status === 'paid' && $payment->stripe_mode === 'live' && ! $payment->factura_id)
                                    @if($clients->isNotEmpty())
                                        <form method="POST" action="{{ route('quick-payments.admin.match', $payment->id) }}">
                                            @csrf
                                            <label for="concept-{{ $payment->id }}">Concepto para la factura</label><input class="form-control form-control-sm mb-2" id="concept-{{ $payment->id }}" name="payment_concept" maxlength="500" required value="{{ $payment->payment_concept }}">
                                            <label class="sr-only" for="client-{{ $payment->id }}">Cliente para {{ $payment->payer_name }}</label>
                                            <select id="client-{{ $payment->id }}" class="form-control form-control-sm mb-2" name="client_id" required>
                                                <option value="">Selecciona un cliente</option>
                                                @foreach($clients as $client)
                                                    <option value="{{ $client->id }}">{{ $client->name }} — {{ $client->email }}</option>
                                                @endforeach
                                            </select>
                                            <label class="sr-only" for="note-{{ $payment->id }}">Nota de conciliación (obligatoria)</label>
                                            <textarea id="note-{{ $payment->id }}" class="form-control form-control-sm mb-2" name="note" required rows="2" maxlength="1000" placeholder="Nota de conciliación (obligatoria)"></textarea>
                                            <button class="btn btn-sm btn-outline-primary" type="submit">Conciliar y generar factura</button>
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
                                    @else<span class="text-muted">Los pagos de prueba no generan facturas.</span>@endif
                                @endif
                            </td>
                        </tr>
                    @empty
                        <tr><td colspan="7" class="text-center text-muted p-4">Todavía no hay pagos rápidos.</td></tr>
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
