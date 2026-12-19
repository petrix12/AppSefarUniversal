<x-guest-layout>
    <div class="registration-email-result" style="max-width:560px;margin:2rem auto;padding:2rem;text-align:center">
        <img src="{{ asset('img/logo2.png') }}" alt="Sefar Universal" style="max-width:180px;height:auto;margin-bottom:1.5rem">
        <h1>{{ $confirmed ? 'Tu correo está confirmado' : 'Este enlace ya no está disponible' }}</h1>
        <p>{{ $confirmed ? 'Regresa a la pestaña del formulario para completar tu registro. Tus datos se conservan allí.' : 'Vuelve al formulario y solicita un nuevo enlace de confirmación.' }}</p>
        <a class="btn btn-primary" href="{{ route('register.v2.form') }}">Ir al formulario de registro</a>
    </div>
    @if($confirmed)<script src="{{ asset('js/registration-email-confirmed.js') }}" defer></script>@endif
</x-guest-layout>
