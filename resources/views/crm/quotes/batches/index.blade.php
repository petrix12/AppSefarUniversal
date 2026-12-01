@extends('adminlte::page')
@section('title','Envíos de presupuestos por lotes')
@section('content_header')<div class="d-flex flex-wrap justify-content-between"><h1>Envíos de presupuestos por lotes</h1><a class="btn btn-primary" href="{{ route('crm.quote-batches.create') }}">Importar lista y preparar lote</a></div>@stop
@section('content')
<p>Un servicio por lote, un presupuesto independiente por destinatario. Envío y recordatorios por Amazon SES.</p>
<div class="card"><div class="card-body table-responsive p-0"><table class="table mb-0"><thead><tr><th>Lote</th><th>Servicio</th><th>Estado</th><th>Enviados</th><th></th></tr></thead><tbody>
@forelse($batches as $batch)<tr><td>{{ $batch->name }}<br><small>{{ $batch->created_at->format('d/m/Y H:i') }}</small></td><td>{{ $batch->servicio?->nombre }}</td><td>{{ ['draft'=>'Revisión previa','sending'=>'Enviando','completed'=>'Completado','completed_with_issues'=>'Completado con incidencias','cancelled'=>'Cancelado'][$batch->status]??'En revisión' }}</td><td>{{ $batch->sent_count }}/{{ $batch->recipients_count }}</td><td><a class="btn btn-sm btn-outline-primary" href="{{ route('crm.quote-batches.show',$batch) }}">Ver lote</a></td></tr>
@empty<tr><td colspan="5" class="text-center text-muted py-4">Todavía no hay lotes de presupuestos.</td></tr>@endforelse
</tbody></table></div><div class="card-footer">{{ $batches->links() }}</div></div>
<a href="{{ route('crm.quotes.index') }}">Volver a presupuestos</a>
@stop
