@extends('adminlte::page')
@section('title',$quote->exists?'Editar presupuesto':'Nuevo presupuesto')
@section('content_header')<h1>{{ $quote->exists?'Editar '.$quote->quote_number:'Crear presupuesto' }}</h1>@stop
@section('css')<link rel="stylesheet" href="{{ asset('css/crm-quote-workspace.css') }}">@stop
@section('content')
@php
    $selectedService=old('servicio_id',$quote->servicio_id);
    $presets=$serviceTemplates;
    $preset=$presets->get($selectedService,['template_id'=>null,'content'=>[]]);
    $content=$quote->profile?->content ?: $preset['content'];
    $templateId=$quote->profile?->template_id ?: $preset['template_id'];
@endphp
<div class="quote-workspace">
    <p class="qw-lead">Elija un servicio, seleccione al representado y revise el importe. La propuesta y el correo se preparan con la plantilla del servicio.</p>
    <nav class="qw-steps" aria-label="Pasos del presupuesto"><a class="qw-step-link" href="#quote-pick-service"><span>1</span> Servicio</a><a class="qw-step-link" href="#quote-pick-contact"><span>2</span> Representado</a><a class="qw-step-link" href="#quote-conditions"><span>3</span> Importe y revisión</a></nav>
    @if($errors->any())<div class="alert alert-danger"><ul class="mb-0">@foreach($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul></div>@endif
    <form method="POST" action="{{ $action }}" data-quote-editor id="crm-quote-form">
    @csrf @if($method!=='POST') @method($method) @endif
    <div class="row"><div class="col-xl-8">
        <section id="quote-pick-service" class="qw-panel"><div class="qw-panel-heading"><span class="qw-step-number">1</span><div><h2>Seleccione el servicio</h2><p>La plantilla y el precio se cargan al seleccionarlo.</p></div></div>
        @include('crm.quotes.partials.service-picker')
        </section>
        <section id="quote-pick-contact" class="qw-panel"><div class="qw-panel-heading"><span class="qw-step-number">2</span><div><h2>¿Para quién es la propuesta?</h2><p>Busque y seleccione un contacto registrado.</p></div></div>
        @include('crm.partials.contact-picker',['leadId'=>$quote->lead_id,'clientId'=>$quote->client_id])
        </section>
        <section id="quote-conditions" class="qw-panel"><div class="qw-panel-heading"><span class="qw-step-number">3</span><div><h2>Honorarios y condiciones</h2><p>Puede ajustar el importe antes de revisar y enviar.</p></div></div>
        @foreach(old('items',$items) as $index=>$item)
        <div class="form-row quote-item">
            <div class="form-group col-md-6"><label>Servicio seleccionado</label><input class="form-control quote-item-service" value="{{ $preset['name']??$quote->servicio?->nombre??'' }}" readonly aria-label="Servicio seleccionado"></div>
            <div class="form-group col-md-2"><label>Cantidad</label><input type="number" name="items[{{ $index }}][quantity]" class="form-control quote-quantity" min="0.01" max="1000000" step="0.01" value="{{ $item['quantity']??1 }}" required></div>
            <div class="form-group col-md-4"><label>Honorarios unitarios</label><input type="number" name="items[{{ $index }}][unit_price]" class="form-control quote-price" min="0" max="999999.99" step="0.01" value="{{ $item['unit_price']??0 }}" required></div>
        </div>
        @endforeach
        <div class="form-row"><div class="form-group col-md-4"><label>Moneda</label><select class="form-control" name="currency">@foreach(['EUR','USD','GBP'] as $currency)<option @selected(old('currency',$quote->currency?:'EUR')===$currency)>{{ $currency }}</option>@endforeach</select></div><div class="form-group col-md-4"><label>Impuestos (%)</label><input type="number" class="form-control" name="tax_percent" min="0" max="100" step="0.01" value="{{ old('tax_percent',$quote->subtotal>0?round($quote->tax_amount/$quote->subtotal*100,2):0) }}"></div><div class="form-group col-md-4"><label>Fecha límite (opcional)</label><input class="form-control" type="date" name="valid_until" value="{{ old('valid_until',$quote->valid_until?->format('Y-m-d')) }}"></div></div>
        <input type="hidden" name="followups_enabled" value="0"><label class="qw-toggle"><input type="checkbox" name="followups_enabled" value="1" @checked(old('followups_enabled',$quote->profile?->followups_enabled??true))><span>Activar seguimiento automático<p>Hasta 3 recordatorios, separados por 15 días.</p></span></label>
        </section>
        <details class="qw-panel qw-details"><summary><i class="fas fa-sliders-h mr-2" aria-hidden="true"></i> Personalizar propuesta <span>Opcional · textos, correo y condiciones</span></summary>
        @if($quote->exists)<button type="button" class="btn btn-outline-primary btn-sm mb-3" id="quote-reload-template">Cargar la plantilla actual del servicio</button><p class="small text-muted">Sustituye los textos y honorarios del borrador por los de la plantilla seleccionada.</p>@endif
        <div class="form-group"><label>Nombre del presupuesto</label><input name="title" class="form-control" maxlength="255" value="{{ old('title',$quote->title) }}"></div>
        <div class="form-group"><label>Estado al guardar</label><select name="status" class="form-control">@foreach(['draft'=>'Borrador','rejected'=>'Rechazado','expired'=>'Vencido'] as $key=>$label)<option value="{{ $key }}" @selected(old('status',in_array($quote->status,['sent','accepted'])?'draft':$quote->status)===$key)>{{ $label }}</option>@endforeach</select></div>
        @foreach(['item_description','unit_price'] as $hiddenKey)<input type="hidden" name="content[{{ $hiddenKey }}]" value="{{ old('content.'.$hiddenKey,$content[$hiddenKey]??'') }}">@endforeach
        @include('crm.quotes.partials.content-fields',['contentFields'=>array_diff_key($contentFields,['item_description'=>true,'unit_price'=>true])])
        <a href="{{ route('crm.quote-templates.index') }}" target="_blank" rel="noopener">Administrar plantillas por servicio</a>
        </details>
        <div class="qw-actions"><a href="{{ route('crm.quotes.index') }}" class="btn btn-outline-secondary">Volver</a><button class="btn btn-primary"><i class="fas fa-arrow-right mr-2" aria-hidden="true"></i>Guardar y revisar presupuesto</button></div>
    </div><div class="col-xl-4">@include('crm.quotes.partials.editor-summary')</div></div>
    </form>
</div>
@stop
@section('js')<script type="application/json" id="quote-editor-presets">@json($presets)</script><script src="{{ asset('js/crm-quote-editor.js') }}"></script>@stop
