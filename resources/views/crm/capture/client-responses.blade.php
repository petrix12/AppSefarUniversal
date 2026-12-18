@extends('adminlte::page')
@section('title','Formularios recibidos')
@section('content_header')
    @can('crud.users.index')<a href="{{ route('crud.users.edit',$user) }}#client-capture-panel">← Volver a la ficha</a>@endcan
    <h1>Formularios recibidos</h1><p class="text-muted">{{ $user->name }} · {{ $user->email }}</p>
    @if(!empty($selectedResponse))<p><a href="{{ route('crm.capture.client-responses',$user) }}">Ver todo el historial de formularios</a></p>@endif
@stop
@section('content')
    <section class="card"><div class="card-body">@include('crm.capture.partials.contact-responses')</div>
        @if($events->hasPages())<div class="card-footer">{{ $events->links() }}</div>@endif
    </section>
@stop
