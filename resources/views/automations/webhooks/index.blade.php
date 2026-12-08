@extends('adminlte::page')

@section('title', 'Fuentes webhook')
@section('content_header')
    <div class="d-flex justify-content-between align-items-center"><h1>Fuentes webhook</h1><a class="btn btn-primary" href="{{ route('admin.automation-webhooks.create') }}">Nueva fuente</a></div>
@stop
@section('content')
    <div data-role-ai-private="true">
    @if(session('success'))<div class="alert alert-success">{{ session('success') }}</div>@endif
    <div class="card"><div class="card-body table-responsive"><table class="table table-hover"><thead><tr><th>Fuente</th><th>Eventos permitidos</th><th>Entregas</th><th>Estado</th><th></th></tr></thead><tbody>
    @forelse($sources as $source)<tr><td>{{ $source->name }}</td><td>{{ implode(', ', $source->allowed_events ?? []) }}</td><td>{{ $source->deliveries_count }}</td><td>{{ $source->is_enabled ? 'Activa' : 'Desactivada' }}</td><td><a class="btn btn-sm btn-outline-primary" href="{{ route('admin.automation-webhooks.edit', $source) }}">Configurar</a></td></tr>
    @empty<tr><td colspan="5" class="text-muted">No hay fuentes configuradas.</td></tr>@endforelse
    </tbody></table></div>{{ $sources->links() }}</div>
    <section class="card"><div class="card-body"><h2 class="h5">Entregas recientes</h2>
        <div class="table-responsive"><table class="table"><thead><tr><th>Fecha</th><th>Fuente</th><th>Evento</th><th>Estado</th><th>Resultado</th></tr></thead><tbody>
        @forelse($recentDeliveries as $delivery)
            <tr><td>{{ $delivery->created_at?->format('d/m/Y H:i') }}</td><td>{{ $delivery->source?->name ?? 'Fuente no disponible' }}</td><td>{{ $delivery->event_name }}</td><td>{{ ['accepted'=>'En cola', 'processed'=>'Procesada', 'rejected'=>'Rechazada', 'expired'=>'Caducada', 'failed'=>'Fallida'][$delivery->status] ?? $delivery->status }}</td><td>{{ $delivery->failure_code ?? '—' }}</td></tr>
        @empty<tr><td colspan="5">Aún no hay entregas registradas.</td></tr>@endforelse
        </tbody></table></div>
    </div></section>
    </div>
@stop
