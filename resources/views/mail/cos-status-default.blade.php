<div style="font-family:Lato,Arial,sans-serif;color:#093143;line-height:1.6">
    <h2 style="color:#093143">Actualización de tu proceso</h2>
    <p>Hola {{ $vars['first_name'] ?: 'representado' }},</p>
    <p>El estatus de tu proceso <strong>{{ $vars['process_name'] }}</strong> se actualizó a <strong>{{ $vars['status_name'] }}</strong>.</p>
    @if(filled($vars['phase_name']))<p>Etapa: {{ $vars['phase_name'] }}.</p>@endif
    @if(filled($vars['description']))<p>{{ $vars['description'] }}</p>@endif
    <p><a href="{{ $vars['cos_url'] }}" style="color:#a17f48">Consulta tu proceso</a></p>
    <p>Atentamente,<br>Equipo de Sefar Universal</p>
</div>
