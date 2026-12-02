@extends('adminlte::page')

@section('title', $activity->exists ? 'Editar actividad CRM' : 'Nueva actividad CRM')

@section('content_header')
    <h1><i class="fas fa-history mr-2 text-primary"></i>{{ $activity->exists ? 'Editar actividad' : 'Registrar actividad' }}</h1>
@stop

@section('content')
    <div class="card card-outline card-primary"><div class="card-body">
        <form method="POST" action="{{ $action }}">
            @csrf @if($method !== 'POST') @method($method) @endif
            <input type="hidden" name="timezone" value="{{ $timezone }}" data-kalendia-timezone-input>
            @include('kalendia.partials.timezone', ['timezoneContextHelp' => 'Las fechas de la actividad y el seguimiento usan esta zona horaria.'])
            @include('crm.partials.contact-picker', ['leadId' => $activity->lead_id, 'clientId' => $activity->client_id])
            <div class="form-row">
                <div class="form-group col-md-4"><label>Tipo</label><select name="type" class="form-control" required>@foreach(\App\Models\CrmActivity::TYPES as $key => $label)<option value="{{ $key }}" @selected(old('type', $activity->type) === $key)>{{ $label }}</option>@endforeach</select>@error('type')<small class="text-danger">{{ $message }}</small>@enderror</div>
                <div class="form-group col-md-8"><label>Asunto</label><input name="subject" class="form-control" value="{{ old('subject', $activity->subject) }}" maxlength="255" required>@error('subject')<small class="text-danger">{{ $message }}</small>@enderror</div>
                <div class="form-group col-md-6"><label for="activity-occurred">Fecha y hora</label><input id="activity-occurred" type="datetime-local" name="occurred_at" class="form-control" value="{{ old('occurred_at', $activity->occurred_at?->copy()->timezone($timezone)->format('Y-m-d\TH:i')) }}" data-activity-instant="{{ session()->hasOldInput('occurred_at') ? '' : $activity->occurred_at?->toIso8601String() }}" required>@error('occurred_at')<small class="text-danger">{{ $message }}</small>@enderror</div>
                <div class="form-group col-md-6"><label for="activity-follow-up">Próximo seguimiento (opcional)</label><input id="activity-follow-up" type="datetime-local" name="follow_up_at" class="form-control" value="{{ old('follow_up_at', $activity->follow_up_at?->copy()->timezone($timezone)->format('Y-m-d\TH:i')) }}" data-activity-instant="{{ session()->hasOldInput('follow_up_at') ? '' : $activity->follow_up_at?->toIso8601String() }}">@error('follow_up_at')<small class="text-danger">{{ $message }}</small>@enderror
                    @if($activity->follow_up_at)
                        <div class="mt-2">Estado:
                            @if($activity->follow_up_completed_at)
                                <span class="badge badge-success">Completado · @include('crm.partials.local-time', ['date' => $activity->follow_up_completed_at])</span>
                            @else
                                <span class="badge badge-warning">Pendiente</span>
                            @endif
                        </div>
                    @endif
                </div>
                <div class="form-group col-12"><label>Detalle</label><textarea name="details" class="form-control" rows="4" maxlength="10000">{{ old('details', $activity->details) }}</textarea>@error('details')<small class="text-danger">{{ $message }}</small>@enderror</div>
            </div>
            <a href="{{ route('crm.activities.index') }}" class="btn btn-outline-secondary">Volver</a>
            <button class="btn btn-primary">Guardar actividad</button>
        </form>
        @if($activity->exists && $activity->follow_up_at && ! $activity->follow_up_completed_at)
            <form method="POST" action="{{ route('crm.activities.follow-up.complete', $activity) }}" class="mt-3">
                @csrf
                @method('PATCH')
                <input type="hidden" name="follow_up_at" value="{{ $activity->follow_up_at->toIso8601String() }}">
                <button type="submit" class="btn btn-outline-success"><i class="fas fa-check mr-1"></i>Completar seguimiento</button>
            </form>
        @endif
    </div></div>
@stop

@section('js')
    <script src="{{ asset('js/crm-leads.js') }}" defer></script>
@stop
