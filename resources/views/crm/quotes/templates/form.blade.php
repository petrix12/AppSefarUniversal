@extends('adminlte::page')
@section('title','Editar plantilla de presupuesto')
@section('content_header')<h1>{{ $template->exists?'Editar plantilla':'Nueva plantilla por servicio' }}</h1>@stop
@section('content')
@if(session('success'))<div class="alert alert-success">{{ session('success') }}</div>@endif
@if($errors->any())<div class="alert alert-danger">{{ $errors->first() }}</div>@endif
<form method="POST" action="{{ $template->exists?route('crm.quote-templates.update',$template):route('crm.quote-templates.store') }}">
@csrf @if($template->exists) @method('PUT') @endif
<div class="card"><div class="card-body">
<div class="form-group"><label for="template-name">Nombre de la plantilla</label><input id="template-name" name="name" class="form-control" required value="{{ old('name',$template->name) }}"></div>
<div class="form-group"><label for="template-service">Servicio</label><select id="template-service" name="servicio_id" class="form-control" required>@foreach($services as $service)<option value="{{ $service->id }}" @selected((int)old('servicio_id',$template->servicio_id)===(int)$service->id)>{{ $service->nombre }}</option>@endforeach</select></div>
@include('crm.quotes.partials.content-fields',['content'=>$template->content??[]])
</div><div class="card-footer"><a class="btn btn-outline-secondary" href="{{ route('crm.quote-templates.index') }}">Volver</a> <button class="btn btn-primary">Guardar plantilla</button></div></div></form>@stop
@section('js')
@if(!$template->exists)
<script type="application/json" id="quote-template-defaults">@json($serviceDefaults)</script>
<script>(()=>{const defaults=JSON.parse(document.getElementById('quote-template-defaults').textContent);document.getElementById('template-service').addEventListener('change',event=>{const content=defaults[event.target.value];if(!content)return;document.getElementById('template-name').value=`Presupuesto · ${content.headline}`;Object.entries(content).forEach(([key,value])=>{const field=document.getElementById(`quote-content-${key}`);if(field)field.value=value||'';});});})();</script>
@endif
@stop
