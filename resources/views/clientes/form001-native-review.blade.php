@extends('adminlte::page')
@section('title', 'Revisión · Formulario 001')
@section('content_header')<h1>Formularios 001</h1>@stop
@section('content')
<div data-role-ai-private><div class="container-fluid py-4"><div class="row justify-content-center"><div class="col-lg-10">
    <h1 class="h3">Formularios 001 · {{ $user->name }}</h1>
    <p>{{ $user->email }} · {{ $user->passport }}</p>
    @forelse($submissions as $submission)
        <div class="card card-outline card-primary mb-3"><div class="card-header"><strong>{{ $submission->form_id }}</strong> · {{ $submission->created_at->format('d/m/Y H:i') }} · {{ $submission->status }}</div>
            <div class="card-body"><dl class="row mb-0">
                @foreach($submission->responses ?? [] as $name => $value)
                    <dt class="col-sm-5">{{ str_replace('_', ' ', $name) }}</dt><dd class="col-sm-7">{{ is_array($value) ? implode(', ', $value) : $value }}</dd>
                @endforeach
                @foreach($submission->files ?? [] as $field => $file)
                    <dt class="col-sm-5">{{ str_replace('_', ' ', $field) }}</dt><dd class="col-sm-7"><a href="{{ route('clientes.form001-native.file', ['submission' => $submission->id, 'field' => $field]) }}">{{ $file['name'] ?? 'Descargar archivo' }}</a></dd>
                @endforeach
            </dl></div></div>
    @empty <p class="text-muted">No hay formularios recibidos.</p> @endforelse
</div></div></div></div>
@stop
