@once('sefar-turnstile-assets')
    <script src="{{ asset('js/sefar-turnstile.js') }}?v={{ filemtime(public_path('js/sefar-turnstile.js')) }}"></script>
    <script src="https://challenges.cloudflare.com/turnstile/v0/api.js?render=explicit&amp;onload=sefarTurnstileReady" async defer></script>
@endonce
