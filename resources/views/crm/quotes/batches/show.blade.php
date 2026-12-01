@extends('adminlte::page')
@section('title','Revisar lote de presupuestos')
@section('content_header')<div class="d-flex flex-wrap justify-content-between"><h1>{{ $batch->name }}</h1><a class="btn btn-outline-secondary" href="{{ route('crm.quote-batches.index') }}">Volver a lotes</a></div>@stop
@section('content')
@if(session('success'))<div class="alert alert-success">{{ session('success') }}</div>@endif
@if($errors->any())<div class="alert alert-danger">{{ $errors->first() }}</div>@endif
<div class="card card-outline card-primary"><div class="card-body"><h2 class="h4">{{ $batch->servicio?->nombre }} · {{ number_format((float)$batch->prototype['total'],2,',','.') }} {{ $batch->prototype['currency'] }} por presupuesto</h2>
<p>Estado: <strong>{{ ['draft'=>'Revisión previa','sending'=>'Enviando por Amazon SES','completed'=>'Completado','completed_with_issues'=>'Completado con incidencias','cancelled'=>'Cancelado'][$batch->status]??'En revisión' }}</strong> · {{ $counts->sum() }} filas importadas</p>
<div class="d-flex flex-wrap mb-3" style="gap:8px">@foreach($counts as $status=>$count)<span class="badge badge-{{ $status==='sent'?'success':'secondary' }} p-2">{{ $statuses[$status]??$status }}: {{ $count }}</span>@endforeach</div>
<p>Cada correo apto recibirá su propio número de presupuesto, botón Pagar ahora y seguimiento. Solo se enviará a los destinatarios indicados como aptos.</p>
<p><a href="{{ route('crm.quote-batches.preview',$batch) }}" target="_blank" rel="noopener">Vista previa del presupuesto (muestra)</a></p>
@if($batch->status==='draft')
<form class="d-inline-block" method="POST" action="{{ route('crm.quote-batches.confirm',$batch) }}">@csrf<button class="btn btn-primary" @disabled(!$sesReady || !$counts->get('eligible'))>Enviar {{ $counts->get('eligible',0) }} presupuestos por Amazon SES</button></form>
@endif
@if(in_array($batch->status,['draft','sending']))<form class="d-inline-block" method="POST" action="{{ route('crm.quote-batches.cancel',$batch) }}">@csrf<button class="btn btn-outline-secondary">Cancelar envíos pendientes</button></form>@endif
@if(!$sesReady)<p class="text-warning mt-3">Amazon SES necesita configuración antes de enviar.</p>@endif
<details class="mt-3"><summary>Revisar propuesta y correo del lote</summary><p class="mt-2"><strong>{{ $batch->prototype['title'] }}</strong></p>@foreach($batch->prototype['content'] as $key=>$value)<p style="white-space:pre-line"><strong>{{ \App\Services\CrmQuoteTemplates::FIELDS[$key]??$key }}:</strong> {{ $value }}</p>@endforeach</details>
</div></div>
<div class="card"><div class="card-body table-responsive p-0"><table class="table mb-0"><thead><tr><th>Fila</th><th>Nombre</th><th>Correo</th><th>Estado</th><th>Presupuesto</th></tr></thead><tbody>
@foreach($recipients as $recipient)<tr><td>{{ $recipient->row_number }}</td><td>{{ $recipient->name ?: 'Nombre de su cuenta o Representado' }}</td><td>{{ $recipient->email }}</td><td>{{ $statuses[$recipient->status]??$recipient->status }}@if($recipient->reason)<br><small>{{ $recipient->reason }}</small>@endif</td><td>@if($recipient->quote)<a href="{{ route('crm.quotes.show',$recipient->quote) }}">{{ $recipient->quote->quote_number }}</a>@else—@endif</td></tr>@endforeach
</tbody></table></div><div class="card-footer">{{ $recipients->links() }}</div></div>
@if($batch->status==='sending')<p class="text-muted">Los envíos se procesan en segundo plano. <a href="{{ route('crm.quote-batches.show',$batch) }}">Actualizar progreso</a>.</p>@endif
@stop
