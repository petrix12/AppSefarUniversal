@once('sefar-registration-email-assets')
<link rel="stylesheet" href="{{ asset('css/registration-email.css') }}?v={{ filemtime(public_path('css/registration-email.css')) }}">
<script src="{{ asset('js/registration-email.js') }}?v={{ filemtime(public_path('js/registration-email.js')) }}" defer></script>
@endonce
