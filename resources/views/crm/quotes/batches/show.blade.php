@extends('adminlte::page')
@section('title','Revisar lote de presupuestos')
@section('content_header')<div class="d-flex flex-wrap justify-content-between"><h1>{{ $batch->name }}</h1><a class="btn btn-outline-secondary" href="{{ route('crm.quote-batches.index') }}">Volver a lotes</a></div>@stop
@section('css')<link rel="stylesheet" href="{{ asset('css/crm-quote-workspace.css') }}">@stop
@section('content')
<div class="quote-workspace">
@if(session('success'))<div class="alert alert-success">{{ session('success') }}</div>@endif
@if($errors->any())<div class="alert alert-danger">{{ $errors->first() }}</div>@endif
<div class="qw-panel"><div class="d-flex flex-wrap justify-content-between align-items-center"><div><span class="small text-muted">SU LOTE DE PRESUPUESTOS</span><h2 class="h4 mt-2">{{ $batch->prototype['content']['service_name']??$batch->servicio?->nombre }}</h2><p class="mb-0">{{ number_format((float)$batch->prototype['total'],2,',','.') }} {{ $batch->prototype['currency'] }} por presupuesto · {{ ['draft'=>'Revisión previa','sending'=>'Enviando por Amazon SES','completed'=>'Completado','completed_with_issues'=>'Completado con incidencias','cancelled'=>'Cancelado'][$batch->status]??'En revisión' }}</p></div><a class="btn btn-outline-primary mt-2" href="{{ route('crm.quote-batches.preview',$batch) }}" target="_blank" rel="noopener"><i class="far fa-eye mr-2" aria-hidden="true"></i>Vista previa de la propuesta</a></div>
<div class="qw-stats"><div class="qw-stat"><span>Filas importadas</span><strong>{{ $counts->sum() }}</strong></div><div class="qw-stat"><span>{{ $batch->status==='draft'?'Seleccionados para enviar':'Enviados' }}</span><strong id="batch-selected-stat">{{ $batch->status==='draft'?$selectedCount:$counts->get('sent',0) }}</strong></div><div class="qw-stat"><span>Direcciones para revisar</span><strong>{{ $counts->except(['eligible','pending','processing','sent','not_selected','cancelled'])->sum() }}</strong></div></div>
<p class="small text-muted mb-0">Cada destinatario recibe un presupuesto independiente, con su propio PDF, seguimiento y botón Pagar ahora.</p></div>
<form method="POST" action="{{ route('crm.quote-batches.confirm',$batch) }}" id="quote-recipient-selection" data-selection-url="{{ route('crm.quote-batches.selection',$batch) }}" data-selected-count="{{ $selectedCount }}">
@csrf
<div class="qw-panel p-0 overflow-hidden">
@if($batch->status==='draft')
<div class="qw-selection-toolbar"><button type="submit" name="selection_action" value="all" formaction="{{ route('crm.quote-batches.selection',$batch) }}" class="btn btn-sm btn-outline-primary">Seleccionar todos los aptos ({{ $counts->get('eligible',0) }})</button><button type="submit" name="selection_action" value="none" formaction="{{ route('crm.quote-batches.selection',$batch) }}" class="btn btn-sm btn-outline-secondary">Quitar selección</button><span class="qw-selected-count"><span id="batch-selected-label">{{ $selectedCount }}</span> seleccionados</span></div>
<p class="qw-selection-note mb-0" role="status" id="batch-selection-status">Los duplicados, inválidos y bloqueados no se pueden seleccionar.</p>
@endif
<div class="table-responsive"><table class="table qw-table mb-0"><thead><tr><th>@if($batch->status==='draft')<input class="qw-recipient-check" id="quote-select-page" type="checkbox" aria-label="Seleccionar esta página">@endif</th><th>Representado</th><th>Correo</th><th>Estado</th><th>Presupuesto</th></tr></thead><tbody>
@foreach($recipients as $recipient)
<tr><td>@if($batch->status==='draft' && $recipient->status==='eligible')<input type="hidden" name="page_ids[]" value="{{ $recipient->id }}"><input type="checkbox" class="qw-recipient-check quote-recipient-choice" name="recipient_ids[]" value="{{ $recipient->id }}" @checked($recipient->selected) aria-label="Seleccionar {{ $recipient->email }}">@endif</td><td><span class="qw-recipient-avatar" aria-hidden="true">{{ mb_strtoupper(mb_substr($recipient->name ?: $recipient->email,0,1)) }}</span>{{ $recipient->name ?: 'Representado' }}</td><td>{{ $recipient->email }}</td><td><span class="badge badge-{{ $recipient->status==='sent'?'success':($recipient->status==='eligible'?'info':'secondary') }}">{{ $statuses[$recipient->status]??$recipient->status }}</span>@if($recipient->reason)<br><small class="text-muted">{{ $recipient->reason }}</small>@endif</td><td>@if($recipient->quote)<a href="{{ route('crm.quotes.show',$recipient->quote) }}">{{ $recipient->quote->quote_number }}</a>@else—@endif</td></tr>
@endforeach
</tbody></table></div><div class="p-3">{{ $recipients->links() }}</div></div>
@if($batch->status==='draft')
<input type="hidden" name="mode" value="page">
<div class="qw-actions"><button class="btn btn-outline-secondary" type="submit" formaction="{{ route('crm.quote-batches.selection',$batch) }}">Guardar selección</button><button class="btn btn-primary" id="batch-confirm-send" data-ses-ready="{{ $sesReady?1:0 }}" @disabled(!$sesReady || !$selectedCount)><i class="fas fa-paper-plane mr-2" aria-hidden="true"></i>Enviar <span id="batch-send-count">{{ $selectedCount }}</span> presupuestos por Amazon SES</button></div>
@endif
</form>
@if(in_array($batch->status,['draft','sending']))<form method="POST" action="{{ route('crm.quote-batches.cancel',$batch) }}" class="mt-3">@csrf<button class="btn btn-link text-muted">Cancelar envíos pendientes</button></form>@endif
@if(!$sesReady)<p class="text-warning mt-3">Amazon SES necesita configuración antes de enviar.</p>@endif
@if($batch->status==='sending')<p class="text-muted mt-3">Los envíos se procesan en segundo plano. <a href="{{ route('crm.quote-batches.show',$batch) }}">Actualizar progreso</a>.</p>@endif
</div>
@stop
@section('js')@if($batch->status==='draft')<script src="{{ asset('js/crm-quote-recipients.js') }}"></script>@endif@stop
