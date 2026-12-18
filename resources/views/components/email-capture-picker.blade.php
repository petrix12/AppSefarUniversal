<div class="sefar-capture-insert my-2">
    <button type="button" class="btn btn-outline-primary btn-sm" data-email-capture-picker data-capture-target="{{ $target??'' }}" data-capture-mode="{{ $mode??'text' }}" data-capture-options-url="{{ route('crm.capture.email-options') }}"><i class="fas fa-mouse-pointer mr-1" aria-hidden="true"></i> Insertar formulario o CTA</button>
    <small class="text-muted d-block mt-1">Selecciona un recurso publicado. Se añadirá como un bloque con su enlace.</small>
</div>
@once
<link rel="stylesheet" href="{{ asset('css/email-capture-picker.css') }}">
<script defer src="{{ asset('js/email-capture-picker.js') }}"></script>
@endonce
