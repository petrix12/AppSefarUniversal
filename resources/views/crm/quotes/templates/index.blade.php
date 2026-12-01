@extends('adminlte::page')
@section('title','Plantillas de presupuestos')
@section('content_header')<div class="d-flex flex-wrap justify-content-between"><h1>Plantillas de presupuestos</h1><a class="btn btn-primary" href="{{ route('crm.quote-templates.create') }}">Nueva plantilla por servicio</a></div>@stop
@section('content')
<p>Personaliza el texto y los conceptos sugeridos de cada servicio. Los presupuestos ya guardados conservan su propia versión editable.</p>
<p><a href="{{ route('crm.quotes.index') }}">Volver a presupuestos</a></p>
<div class="card"><div class="table-responsive"><table class="table mb-0"><thead><tr><th>Plantilla</th><th>Servicio</th><th>Versión</th><th></th></tr></thead><tbody>
@foreach($templates as $template)<tr><td>{{ $template->name }}</td><td>{{ $template->servicio?->nombre ?: 'Pendiente de asociar a un servicio' }}</td><td>{{ $template->revision }}</td><td><a class="btn btn-outline-primary btn-sm" href="{{ route('crm.quote-templates.edit',$template) }}">Editar plantilla</a></td></tr>@endforeach
</tbody></table></div></div>@stop
