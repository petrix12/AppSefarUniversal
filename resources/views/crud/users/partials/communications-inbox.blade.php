@php
    $cosCommunicationRequestId = (string) \Illuminate\Support\Str::uuid();
@endphp
<section id="client-communications" class="card mt-4" aria-labelledby="client-communications-heading">
    <div class="card-header d-flex justify-content-between align-items-center flex-wrap" style="gap:.6rem">
        <div><h2 id="client-communications-heading" class="h4 mb-1">Comunicaciones</h2><p class="text-muted mb-0">Conversaciones vinculadas a este representado.</p></div>
        <a class="btn btn-sm btn-outline-primary" href="{{ route('communications.index', ['client' => $user->id]) }}">Abrir bandeja general</a>
    </div>
    <div class="card-body">
        @if(session('success'))<div class="alert alert-success">{{ session('success') }}</div>@endif
        @if($errors->any())<div class="alert alert-danger">{{ $errors->first() }}</div>@endif
        @if($cosCommunicationThreads->isEmpty())
            <p class="text-muted">Todavía no hay conversaciones registradas.</p>
            <form method="POST" action="{{ route('crud.users.communications.send', $user) }}" class="border rounded p-3">
                @csrf<input type="hidden" name="request_id" value="{{ $cosCommunicationRequestId }}">
                @include('components.communication-sender',['account'=>$cosCommunicationAccount,'id'=>'cos-comms-sender'])
                <label for="cos-comms-subject">Asunto</label><input id="cos-comms-subject" class="form-control mb-2" name="subject" maxlength="180" required value="{{ old('subject') }}">
                <label for="cos-comms-body">Mensaje</label><textarea id="cos-comms-body" class="form-control mb-2" name="body" rows="4" maxlength="12000" required>{{ old('body') }}</textarea>
                @include('components.email-capture-picker',['target'=>'#cos-comms-body'])
                @if($cosCommunicationAccount?->ready() || (app(\App\Services\CommunicationAccess::class)->administrator(auth()->user()) && app(\App\Services\SharedCommunicationMail::class)->ready()))<button class="btn btn-primary">Enviar correo</button>@else<a class="btn btn-outline-primary" href="{{ route('communications.settings') }}">Configurar y probar correo</a>@endif
            </form>
        @else
            <div class="row">
                <div class="col-lg-4 mb-3">
                    <div class="list-group">
                        @foreach($cosCommunicationThreads as $thread)
                            <a class="list-group-item list-group-item-action {{ $cosCommunicationThread?->id === $thread->id ? 'active' : '' }}" href="{{ route('crud.users.edit', $user) }}?comms_thread={{ $thread->id }}#client-communications-panel">
                                <strong>{{ config('communications.channels.'.$thread->channel, $thread->channel) }}</strong>
                                <small class="d-block">{{ ($thread->last_message_at ?: $thread->created_at)?->timezone('America/Caracas')->format('d/m/Y H:i') }} · {{ $thread->pending_count }} sin atender</small>
                                <span class="d-block text-truncate">{{ \Illuminate\Support\Str::limit($thread->latestMessage?->body ?: 'Sin mensajes de texto', 100) }}</span>
                            </a>
                        @endforeach
                    </div>
                </div>
                <div class="col-lg-8">
                    @if($cosCommunicationThread)
                        <div class="border rounded p-3 mb-3" style="max-height:440px;overflow:auto">
                            @forelse($cosCommunicationMessages as $message)
                                <article class="border-bottom pb-2 mb-2">
                                    <div class="d-flex justify-content-between"><strong>{{ $message->direction === 'in' ? $user->name : ($message->senderAccount?->display_name ?: $message->sender_email ?: 'Sefar Universal') }}</strong><small>{{ ($message->received_at ?: $message->sent_at ?: $message->created_at)?->timezone('America/Caracas')->format('d/m/Y H:i') }}</small></div>
                                    @if($message->subject)<div class="font-weight-bold">{{ $message->subject }}</div>@endif
                                    <p class="mb-1" style="white-space:pre-wrap">{{ $message->body ?: 'Mensaje sin texto disponible.' }}</p>
                                    @if($message->direction === 'in' && !$message->handled_at)
                                        <form method="POST" action="{{ route('crud.users.communications.handled', [$user, $message]) }}">@csrf<button class="btn btn-sm btn-link p-0">Marcar atendida</button></form>
                                    @elseif($message->direction === 'in')<small class="text-muted">Atendida</small>@endif
                                </article>
                            @empty<p class="text-muted">Esta conversación aún no tiene mensajes.</p>@endforelse
                        </div>
                    @endif
                    @if(!$cosCommunicationThread || ($cosCommunicationThread->channel === 'email' && blank($cosCommunicationThread->external_source)))
                        <form method="POST" action="{{ route('crud.users.communications.send', $user) }}" class="border rounded p-3">
                            @csrf<input type="hidden" name="request_id" value="{{ $cosCommunicationRequestId }}"><input type="hidden" name="thread_id" value="{{ $cosCommunicationThread?->id }}">
                            <input type="hidden" name="reply_to_message_id" value="{{ $cosCommunicationMessages->where('direction', 'in')->last()?->id }}">
                            @include('components.communication-sender',['account'=>$cosCommunicationAccount,'id'=>'cos-comms-sender'])
                            <label for="cos-comms-subject">Asunto</label><input id="cos-comms-subject" class="form-control mb-2" name="subject" maxlength="180" required value="{{ old('subject', $cosCommunicationMessages->last()?->subject) }}">
                            <label for="cos-comms-body">Mensaje</label><textarea id="cos-comms-body" class="form-control mb-2" name="body" rows="4" maxlength="12000" required>{{ old('body') }}</textarea>
                            @include('components.email-capture-picker',['target'=>'#cos-comms-body'])
                            @if($cosCommunicationAccount?->ready() || (app(\App\Services\CommunicationAccess::class)->administrator(auth()->user()) && app(\App\Services\SharedCommunicationMail::class)->ready()))<button class="btn btn-primary">Enviar correo</button>@else<a class="btn btn-outline-primary" href="{{ route('communications.settings') }}">Configurar y probar correo</a>@endif
                        </form>
                    @elseif($cosCommunicationThread->external_source)
                        <p class="alert alert-info mb-0">Historial importado desde {{ $cosCommunicationThread->external_source }}. Responde desde su plataforma de origen.</p>
                    @else<p class="text-muted">Este canal se responde desde la bandeja de comunicaciones.</p>@endif
                </div>
            </div>
        @endif
    </div>
</section>
