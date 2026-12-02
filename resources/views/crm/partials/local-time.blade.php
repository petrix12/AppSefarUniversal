@if($date)
    <time datetime="{{ $date->toIso8601String() }}" data-kalendia-instant="{{ $date->toIso8601String() }}">{{ $date->copy()->timezone($timezone)->format('d/m/Y H:i') }}</time>
@else
    <span class="text-muted">Sin actividad</span>
@endif
