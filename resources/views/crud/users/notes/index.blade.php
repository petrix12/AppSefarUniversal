@extends('adminlte::page')

@section('title', 'Notas de ' . $client->name)

@section('content_header')
    <div class="d-flex flex-wrap justify-content-between align-items-center">
        <div>
            <h1>Notas de {{ $client->name }}</h1>
            <p class="text-muted mb-0">
                {{ $client->email }}
                @if($client->passport)
                    · Pasaporte: {{ $client->passport }}
                @endif
            </p>
        </div>
        <a href="{{ route('crud.users.edit', $client) }}" class="btn btn-outline-secondary mt-2">
            Volver a la ficha del representado
        </a>
    </div>
@stop

@section('content')
    @if(session('success'))
        <div class="alert alert-success" role="status">{{ session('success') }}</div>
    @endif

    @include('crud.users.notes.panel', ['embedded' => false])
@stop
