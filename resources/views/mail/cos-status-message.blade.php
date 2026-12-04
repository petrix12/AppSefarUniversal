@component('mail.layouts.base', ['title' => $content['subject'] ?? 'Tu expediente tiene una actualización'])
{!! $htmlBody !!}
@endcomponent
