{{ $context['title'] }}

{{ $context['contact_name'] }} · {{ $context['description'] }}
Responsable: {{ $context['owner_name']??'Pendiente de asignación' }}.
{{ !empty($context['task_id'])?'Se ha creado una tarea de seguimiento para su responsable.':'El seguimiento requiere revisión de la asignación del contacto.' }}

Revisar seguimiento: {{ $followupUrl }}

@if($communicationBody){{ $communicationBody }}@endif

Sefar Universal
