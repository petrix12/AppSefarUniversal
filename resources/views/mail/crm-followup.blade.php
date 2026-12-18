@component('mail.layouts.base',['title'=>'Seguimiento del representado','badge'=>'SEGUIMIENTO INTERNO'])
<h1 style="font-size:25px;line-height:1.4;">{{ $context['title'] }}</h1>
<p><strong>{{ $context['contact_name'] }}</strong> · {{ $context['description'] }}</p>
<p>Responsable: <strong>{{ $context['owner_name']??'Pendiente de asignación' }}</strong>.</p>
<p>{{ !empty($context['task_id'])?'Se ha creado una tarea de seguimiento para su responsable.':'El seguimiento requiere revisión de la asignación del contacto.' }}</p>
<p>Revisa la comunicación en la app y acompaña al representado en su siguiente paso.</p>
@if($communicationBody)<div style="padding:18px 20px;border-left:3px solid #a17f48;background:#edf4f6;white-space:pre-wrap;overflow-wrap:anywhere;">{{ $communicationBody }}</div>@endif
<p style="margin:26px 0;"><a class="sefar-email-action" href="{{ $followupUrl }}" style="display:inline-block;padding:14px 24px;background:#093143;color:#fff;border-radius:8px;text-decoration:none;font-weight:bold;">Revisar seguimiento</a></p>
@endcomponent
