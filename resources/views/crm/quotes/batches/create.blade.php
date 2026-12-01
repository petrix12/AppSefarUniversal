@extends('adminlte::page')
@section('title','Preparar envío de presupuestos')
@section('content_header')<h1>Un servicio, múltiples presupuestos</h1>@stop
@section('css')<link rel="stylesheet" href="{{ asset('css/crm-quote-workspace.css') }}">@stop
@section('content')
@php
    $selectedService=old('servicio_id',$serviceId);
    $templateId=$presets->get($selectedService)['template_id']??null;
@endphp
<div class="quote-workspace">
<p class="qw-lead">Seleccione un servicio y añada su lista. Cada representado recibirá una propuesta individual con su PDF y opción de pago.</p>
<nav class="qw-steps" aria-label="Pasos del envío"><a href="#quote-pick-service" class="qw-step-link"><span>1</span> Servicio</a><a href="#quote-pick-list" class="qw-step-link"><span>2</span> Destinatarios</a><a href="#quote-batch-conditions" class="qw-step-link"><span>3</span> Revisar y enviar</a></nav>
@if($errors->any())<div class="alert alert-danger"><ul class="mb-0">@foreach($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul></div>@endif
@if(!$sesReady)<div class="alert alert-warning">Configure Amazon SES en Correo de la app para enviar el lote. Puede preparar y revisar la lista.</div>@endif
<form method="POST" action="{{ route('crm.quote-batches.store') }}" enctype="multipart/form-data" data-quote-editor>
@csrf<input type="hidden" name="uuid" value="{{ old('uuid',(string)\Illuminate\Support\Str::uuid()) }}">
<div class="row"><div class="col-xl-8">
<section class="qw-panel" id="quote-pick-service"><div class="qw-panel-heading"><span class="qw-step-number">1</span><div><h2>Seleccione el servicio</h2><p>Una plantilla aprobada y un mismo precio para el lote.</p></div></div>
@include('crm.quotes.partials.service-picker')
</section>
<section class="qw-panel" id="quote-pick-list"><div class="qw-panel-heading"><span class="qw-step-number">2</span><div><h2>Añada sus destinatarios</h2><p>Importe la lista y elija a quién enviar en el siguiente paso.</p></div></div>
<label class="qw-dropzone" id="quote-file-drop" for="quote-recipient-file"><i class="fas fa-cloud-upload-alt" aria-hidden="true"></i><strong>Arrastre su lista aquí</strong><span>o haga clic para seleccionar un archivo</span><input type="file" id="quote-recipient-file" name="recipients" accept=".csv,.txt,.xlsx" aria-label="Importar Excel (.xlsx) o CSV"></label>
<p class="qw-file-status" id="quote-file-status" role="status">CSV o Excel · hasta {{ config('crm_quotes.max_import_rows') }} filas · 5 MB</p>
<p class="small text-muted mb-3">Columnas <strong>email</strong> o <strong>correo</strong>; nombre y apellidos son opcionales. <a href="{{ route('crm.quote-batches.sample') }}">Descargar lista de ejemplo</a></p>
<details class="qw-details"><summary>Prefiero pegar los correos</summary><textarea class="form-control" name="recipient_text" rows="5" placeholder="Un correo por línea">{{ old('recipient_text') }}</textarea></details>
</section>
<section class="qw-panel" id="quote-batch-conditions"><div class="qw-panel-heading"><span class="qw-step-number">3</span><div><h2>Importe de cada presupuesto</h2><p>Este será el importe de cada propuesta del lote.</p></div></div>
<div class="form-row"><div class="form-group col-md-6"><label>Honorarios por representado</label><input id="quote-content-unit_price" type="number" name="content[unit_price]" min="1" max="999999.99" step="0.01" class="form-control" value="{{ old('content.unit_price',$content['unit_price']??0) }}" required></div><div class="form-group col-md-3"><label>Moneda</label><select class="form-control" name="currency">@foreach(['EUR','USD','GBP'] as $currency)<option @selected(old('currency','EUR')===$currency)>{{ $currency }}</option>@endforeach</select></div><div class="form-group col-md-3"><label>Impuesto (%)</label><input type="number" name="tax_percent" class="form-control" min="0" max="100" step="0.01" value="{{ old('tax_percent',0) }}" required></div></div>
<input type="hidden" name="followups_enabled" value="0"><label class="qw-toggle"><input type="checkbox" name="followups_enabled" value="1" @checked(old('followups_enabled',true))><span>Activar seguimiento automático<p>Hasta 3 recordatorios por presupuesto, cada 15 días.</p></span></label>
</section>
<details class="qw-panel qw-details"><summary><i class="fas fa-sliders-h mr-2" aria-hidden="true"></i> Personalizar propuesta <span>Opcional · nombre del lote, textos y vigencia</span></summary>
<div class="form-row"><div class="form-group col-md-6"><label>Nombre del lote</label><input class="form-control" name="batch_name" maxlength="255" value="{{ old('batch_name') }}" placeholder="Se genera con el servicio y la fecha"></div><div class="form-group col-md-6"><label>Fecha límite (opcional)</label><input class="form-control" type="date" name="valid_until" value="{{ old('valid_until') }}"></div></div>
<input type="hidden" name="title" value="{{ old('title',$content['headline']??'') }}">
@include('crm.quotes.partials.content-fields',['contentFields'=>array_diff_key($contentFields,['unit_price'=>true])])
</details>
<div class="qw-actions"><a href="{{ route('crm.quote-batches.index') }}" class="btn btn-outline-secondary">Volver</a><button class="btn btn-primary"><i class="fas fa-users mr-2" aria-hidden="true"></i>Revisar destinatarios</button></div>
</div><div class="col-xl-4">@include('crm.quotes.partials.editor-summary',['mass'=>true])</div></div>
</form></div>
@stop
@section('js')<script type="application/json" id="quote-editor-presets">@json($presets)</script><script src="{{ asset('js/crm-quote-editor.js') }}"></script>@stop
