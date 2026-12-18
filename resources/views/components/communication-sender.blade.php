@php
    $senderAdmin=app(\App\Services\CommunicationAccess::class)->administrator(auth()->user());
    $personalReady=$account?->ready()??false;
    $sharedReady=$senderAdmin && app(\App\Services\SharedCommunicationMail::class)->ready();
    $senderChoice=old('sender',$personalReady?'personal':($sharedReady?'app':'personal'));
@endphp
@if($senderAdmin)
    <div class="communication-sender-choice mb-2">
        <label for="{{ $id }}" class="mb-1">Enviar desde</label>
        <select id="{{ $id }}" name="sender" class="form-control" aria-describedby="{{ $id }}-help">
            <option value="personal" @selected($senderChoice==='personal') @disabled(!$personalReady)>{{ auth()->user()->email }} · Mi correo{{ $personalReady?'':' (pendiente de conexión)' }}</option>
            <option value="app" @selected($senderChoice==='app') @disabled(!$sharedReady)>app@sefaruniversal.eu · Correo de la app{{ $sharedReady?'':' (pendiente de prueba)' }}</option>
        </select>
        <small id="{{ $id }}-help" class="form-text text-muted">El remitente elegido se guardará en el historial.@unless($sharedReady) <a href="{{ route('communications.settings') }}#shared-mail">Configurar correo compartido</a>.@endunless</small>
    </div>
@else
    <p class="small text-muted mb-2">De: <strong>{{ $personalReady?$account->email:'Configura tu cuenta de correo' }}</strong></p>
@endif
