@extends('adminlte::page')

@section('title', 'Banner del COS')

@section('content_header')
    <h1>Banner del COS</h1>
@stop

@section('content')
<div style="max-width: 920px">
    <p class="text-muted mb-4">Imagen compartida en las páginas de clientes COS. Se recomienda 1600 × 400 px.</p>

    @if (session('status')) <div class="alert alert-success" role="status">{{ session('status') }}</div> @endif
    @if (! $configuration['image'])
        <div class="border rounded p-4 mb-4 text-center text-muted" style="aspect-ratio:4/1;display:grid;place-items:center">Vista previa del banner · 4:1</div>
    @else
        <div class="mb-4" style="aspect-ratio:4/1;overflow:hidden;background:#f3f5f6">
            <img src="{{ \Illuminate\Support\Facades\Storage::disk('public')->url($configuration['image']) }}" alt="{{ $configuration['alt'] }}" style="width:100%;height:100%;object-fit:cover">
        </div>
    @endif

    <form method="POST" action="/admin/cos-banner" enctype="multipart/form-data" class="border rounded p-4">
        @csrf @method('PUT')
        <div class="mb-3">
            <label for="image" class="form-label">Imagen nueva</label>
            <input id="image" name="image" type="file" accept="image/jpeg,image/png,image/webp" @required(! $configuration['image']) class="form-control @error('image') is-invalid @enderror">
            <div class="form-text">JPG, PNG o WebP · máximo 4 MB.</div>
            @error('image') <div class="invalid-feedback">{{ $message }}</div> @enderror
        </div>
        <div class="mb-3">
            <label for="url" class="form-label">Enlace (opcional)</label>
            <input id="url" name="url" type="url" inputmode="url" value="{{ old('url', $configuration['url']) }}" class="form-control @error('url') is-invalid @enderror" placeholder="https://…">
            @error('url') <div class="invalid-feedback">{{ $message }}</div> @enderror
        </div>
        <div class="mb-3">
            <label for="alt" class="form-label">Texto alternativo</label>
            <input id="alt" name="alt" type="text" maxlength="160" value="{{ old('alt', $configuration['alt']) }}" class="form-control @error('alt') is-invalid @enderror">
            @error('alt') <div class="invalid-feedback">{{ $message }}</div> @enderror
        </div>
        <div class="form-check mb-4">
            <input id="enabled" name="enabled" type="checkbox" value="1" @checked(old('enabled', $configuration['enabled'])) class="form-check-input">
            <label for="enabled" class="form-check-label">Mostrar el banner en COS</label>
        </div>
        <button class="btn btn-primary" type="submit">Guardar banner</button>
    </form>
</div>
@stop
