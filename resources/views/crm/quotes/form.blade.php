@extends('adminlte::page')

@section('title', $quote->exists ? 'Editar presupuesto CRM' : 'Nuevo presupuesto CRM')

@section('content_header')
    <h1><i class="fas fa-file-invoice-dollar mr-2 text-primary"></i>{{ $quote->exists ? 'Editar presupuesto '.$quote->quote_number : 'Nuevo presupuesto' }}</h1>
@stop

@section('content')
    @php
        $selectedService = old('servicio_id', $quote->servicio_id);
        $preset = $serviceTemplates->get($selectedService, ['template_id'=>null,'content'=>[]]);
        $content = $quote->profile?->content ?: $preset['content'];
    @endphp
    @if($errors->any())<div class="alert alert-danger"><ul class="mb-0">@foreach($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul></div>@endif
    <div class="card card-outline card-primary"><div class="card-body">
        <form method="POST" action="{{ $action }}" id="crm-quote-form">
            @csrf @if($method !== 'POST') @method($method) @endif
            @include('crm.partials.contact-picker', ['leadId' => $quote->lead_id, 'clientId' => $quote->client_id])
            <div class="form-row align-items-end">
                <div class="form-group col-md-8"><label for="quote-service">Servicio presupuestado</label><select id="quote-service" name="servicio_id" class="form-control" required><option value="">Seleccione un servicio</option>@foreach($services as $service)<option value="{{ $service->id }}" @selected((string)$selectedService===(string)$service->id)>{{ $service->nombre }}</option>@endforeach</select></div>
                <div class="form-group col-md-4"><button class="btn btn-outline-primary" type="button" id="load-quote-template">Cargar plantilla del servicio</button></div>
            </div>
            <p class="small text-muted">Un presupuesto corresponde a un servicio. Puede ajustar los conceptos, el importe y los textos antes de enviarlo. Cambiar de servicio o cargar la plantilla sustituye los textos y conceptos del formulario.</p>
            <input type="hidden" name="template_id" id="quote-template-id" value="{{ old('template_id',$quote->profile?->template_id ?: $preset['template_id']) }}">
            <div class="form-row">
                <div class="form-group col-md-8"><label>Nombre del presupuesto</label><input name="title" class="form-control" value="{{ old('title', $quote->title) }}" required maxlength="255">@error('title')<small class="text-danger">{{ $message }}</small>@enderror</div>
                <div class="form-group col-md-2"><label>Moneda</label><select name="currency" class="form-control">@foreach(['EUR','USD','GBP'] as $currency)<option @selected(old('currency',$quote->currency ?: 'EUR')===$currency)>{{ $currency }}</option>@endforeach</select></div>
                <div class="form-group col-md-2"><label>Válido hasta</label><input type="date" name="valid_until" class="form-control" value="{{ old('valid_until', optional($quote->valid_until)->format('Y-m-d')) }}"></div>
                <div class="form-group col-md-8"><label>Descripción</label><textarea name="description" class="form-control" rows="2">{{ old('description', $quote->description) }}</textarea></div>
                <div class="form-group col-md-2"><label>Impuesto (%)</label><input type="number" name="tax_percent" class="form-control" min="0" max="100" step="0.01" value="{{ old('tax_percent', $quote->subtotal > 0 ? round(((float) $quote->tax_amount / (float) $quote->subtotal) * 100, 2) : 0) }}"></div>
                <div class="form-group col-md-2"><label>Estado al guardar</label><select name="status" class="form-control">@foreach(array_intersect_key($statuses,array_flip(['draft','rejected','expired'])) as $key => $label)<option value="{{ $key }}" @selected(old('status', in_array($quote->status,['sent','accepted'])?'draft':$quote->status) === $key)>{{ $label }}</option>@endforeach</select></div>
            </div>
            <div class="d-flex align-items-center justify-content-between mb-2"><h5 class="mb-0">Conceptos</h5><button type="button" class="btn btn-sm btn-outline-primary" id="add-quote-item"><i class="fas fa-plus mr-1"></i>Añadir concepto</button></div>
            @error('items')<small class="text-danger d-block mb-2">{{ $message }}</small>@enderror
            <div id="quote-items">
                @foreach(old('items', $items) as $index => $item)
                    <div class="form-row quote-item align-items-end">
                        <div class="form-group col-md-6"><label>Descripción</label><input name="items[{{ $index }}][description]" class="form-control" value="{{ $item['description'] ?? '' }}" required></div>
                        <div class="form-group col-md-2"><label>Cantidad</label><input type="number" name="items[{{ $index }}][quantity]" class="form-control quote-quantity" min="0.01" step="0.01" value="{{ $item['quantity'] ?? 1 }}" required></div>
                        <div class="form-group col-md-3"><label>Precio unitario</label><input type="number" name="items[{{ $index }}][unit_price]" class="form-control quote-price" min="0" step="0.01" value="{{ $item['unit_price'] ?? 0 }}" required></div>
                        <div class="form-group col-md-1"><button type="button" class="btn btn-outline-danger remove-quote-item" aria-label="Quitar concepto"><i class="fas fa-trash"></i></button></div>
                    </div>
                @endforeach
            </div>
            <div class="text-right border-top pt-3 mb-3"><div>Subtotal: <strong id="quote-subtotal">0</strong></div><div>Impuestos: <strong id="quote-tax">0</strong></div><h4>Total: <strong id="quote-total">0</strong></h4><small class="text-muted">Los totales se calculan también en el servidor al guardar.</small></div>
            <div class="card card-outline card-secondary"><div class="card-header"><h3 class="card-title">Textos del presupuesto y del correo</h3></div><div class="card-body">
                @include('crm.quotes.partials.content-fields')
                <a href="{{ route('crm.quote-templates.index') }}" target="_blank" rel="noopener">Administrar las plantillas reutilizables por servicio</a>
            </div></div>
            <div class="form-group"><input type="hidden" name="followups_enabled" value="0"><div class="custom-control custom-switch"><input id="quote-followups" type="checkbox" name="followups_enabled" value="1" class="custom-control-input" @checked(old('followups_enabled',$quote->profile?->followups_enabled ?? true))><label class="custom-control-label" for="quote-followups">Seguimiento cada 15 días, máximo 3 recordatorios por presupuesto</label></div><small class="text-muted">Se detiene al registrar una respuesta, pago, aceptación, rechazo o solicitud de no continuar. Guardar una revisión requiere volver a enviarla.</small></div>
            <a href="{{ route('crm.quotes.index') }}" class="btn btn-outline-secondary">Volver</a><button class="btn btn-primary">Guardar presupuesto</button>
        </form>
    </div></div>
@stop

@section('js')
<script type="application/json" id="quote-service-templates">@json($serviceTemplates)</script>
<script>
(() => {
    const container = document.getElementById('quote-items');
    const itemMarkup = index => `<div class="form-row quote-item align-items-end"><div class="form-group col-md-6"><label>Descripción</label><input name="items[${index}][description]" class="form-control" required></div><div class="form-group col-md-2"><label>Cantidad</label><input type="number" name="items[${index}][quantity]" class="form-control quote-quantity" min="0.01" step="0.01" value="1" required></div><div class="form-group col-md-3"><label>Precio unitario</label><input type="number" name="items[${index}][unit_price]" class="form-control quote-price" min="0" step="0.01" value="0" required></div><div class="form-group col-md-1"><button type="button" class="btn btn-outline-danger remove-quote-item" aria-label="Quitar concepto"><i class="fas fa-trash"></i></button></div></div>`;
    const recalc = () => {
        const subtotal = [...container.querySelectorAll('.quote-item')].reduce((sum, row) => {
            const quantity=Math.round((Number(row.querySelector('.quote-quantity').value)||0)*100)/100;
            const price=Math.round((Number(row.querySelector('.quote-price').value)||0)*100)/100;
            return sum+Math.round(quantity*price*100);
        }, 0)/100;
        const tax = Math.round(subtotal * (Number(document.querySelector('[name="tax_percent"]').value) || 0))/100;
        const currency = (document.querySelector('[name="currency"]').value || 'EUR').toUpperCase();
        const format = value => `${value.toFixed(2)} ${currency}`;
        document.getElementById('quote-subtotal').textContent = format(subtotal);
        document.getElementById('quote-tax').textContent = format(tax);
        document.getElementById('quote-total').textContent = format(subtotal + tax);
    };
    document.getElementById('add-quote-item').addEventListener('click', () => {
        const index = Math.max(-1, ...[...container.querySelectorAll('[name^="items["]')].map(input => Number(input.name.match(/items\[(\d+)\]/)?.[1] ?? -1))) + 1;
        container.insertAdjacentHTML('beforeend', itemMarkup(index));
        recalc();
    });
    container.addEventListener('click', event => {
        const button = event.target.closest('.remove-quote-item');
        if (!button) return;
        if (container.querySelectorAll('.quote-item').length > 1) button.closest('.quote-item').remove();
        recalc();
    });
    document.getElementById('crm-quote-form').addEventListener('input', recalc);
    const presets = JSON.parse(document.getElementById('quote-service-templates').textContent);
    const service = document.getElementById('quote-service');
    const loadTemplate = () => {
        const preset = presets[service.value]; if (!preset) return;
        document.getElementById('quote-template-id').value = preset.template_id || '';
        Object.entries(preset.content).forEach(([key,value]) => {
            const input = document.getElementById(`quote-content-${key}`); if (input) input.value=value || '';
        });
        document.querySelector('[name="title"]').value = preset.content.headline;
        container.innerHTML=itemMarkup(0);
        container.querySelector('[name="items[0][description]"]').value = preset.content.item_description;
        container.querySelector('.quote-price').value = preset.content.unit_price;
        recalc();
    };
    service.addEventListener('change',()=>{ document.getElementById('quote-template-id').value=''; loadTemplate(); });
    document.getElementById('load-quote-template').addEventListener('click',loadTemplate);
    recalc();
})();
</script>
@stop
