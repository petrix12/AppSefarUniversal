@extends('adminlte::page')
@section('title','Comunicaciones')
@section('content_header')
<div class="d-flex flex-wrap justify-content-between align-items-center" style="gap:12px"><div><h1>Comunicaciones</h1><p class="text-muted mb-0">Cada conversación, su contexto y el siguiente paso.</p></div><a class="btn btn-outline-primary" href="{{ route('communications.settings') }}"><i class="fas fa-cog" aria-hidden="true"></i> Mi correo y conexiones</a></div>
@stop
@section('css')<link rel="stylesheet" href="{{ asset('css/communications.css') }}?v={{ filemtime(public_path('css/communications.css')) }}">@stop
@section('content')
@php
    $labels=config('communications.channels');
    $icons=['email'=>'envelope','whatsapp'=>'comment','instagram'=>'camera','facebook'=>'comments','telegram'=>'paper-plane'];
    $states=['pending'=>'Pendiente de envío','processing'=>'Enviando','queued'=>'En cola en BrightBean','submitted'=>'Aceptado por BrightBean','sent'=>'Enviado','delivered'=>'Entregado','read'=>'Leído','received'=>'Recibido','failed'=>'Envío fallido','uncertain'=>'Envío por comprobar','cancelled'=>'Envío omitido','deleted'=>'Eliminado en origen'];
    $mailStates=['accepted'=>'Aceptado por el proveedor','delivered'=>'Entrega confirmada','bounced'=>'Correo rebotado','complained'=>'Queja de correo','failed'=>'Fallo del proveedor'];
    $classes=['positive'=>'Interés','help'=>'Necesita ayuda','negative'=>'Negativa','unsubscribe'=>'No desea más correos','unknown'=>'Revisión humana','automatic'=>'Mensaje automático'];
    $currentName=$client?->name ?: $lead?->nombre ?: $selected?->contact_name;
    $currentEmail=$client?->email ?: $lead?->email ?: $selected?->contact_email;
    $folderLabels=\App\Services\CommunicationInbox::FOLDERS;
    $isEmail=!$selected || $selected->channel==='email';
    $isExternal=filled($selected?->external_source);
    $sharedSenderReady=$isAdministrator && app(\App\Services\SharedCommunicationMail::class)->ready();
    $canCompose=($selected || $client || $lead) && (!$isEmail || $mailAccount?->ready() || $sharedSenderReady);
    $aiReplies=$messages?->getCollection()->filter(fn ($entry)=>$entry->direction==='in' && $entry->status!=='deleted' && $entry->classification!=='automatic' && filled($entry->body) && !data_get($entry->headers,'content_unavailable'));
    $aiDefault=request('quote') ? $aiReplies?->first(fn ($entry)=>(int)$entry->quote_id===(int)request('quote')) : $aiReplies?->first();
    $aiDefaultSubject=$aiDefault ? (\Illuminate\Support\Str::startsWith($aiDefault->subject??'','Re:') ? $aiDefault->subject : 'Re: '.($aiDefault->subject ?: ($aiDefault->quote ? 'Presupuesto '.$aiDefault->quote->quote_number : 'Su consulta'))) : '';
@endphp
@if(session('success'))<div class="alert alert-success">{{ session('success') }}</div>@endif
@if($errors->any())<div class="alert alert-danger">{{ $errors->first() }}</div>@endif
<div class="comms-shell">
    <aside class="comms-nav" aria-label="Bandejas">
        <span class="comms-eyebrow">SEFAR UNIVERSAL</span><h2>Tu bandeja</h2>
        <a class="comms-new" href="{{ route('communications.index',['nuevo'=>1]) }}#comms-contact-search"><i class="fas fa-plus" aria-hidden="true"></i> Nueva conversación</a>
        <a class="comms-new" href="{{ route('communications.followups.index') }}"><i class="fas fa-tasks" aria-hidden="true"></i> Avisos y tareas</a>
        <nav>@foreach($folderLabels as $key=>$label)<a href="{{ route('communications.index',array_filter(array_merge(request()->only(['q','channel','account','from','to']),['folder'=>$key]))) }}" class="{{ $folder===$key?'is-active':'' }}"><i class="fas fa-{{ $key==='replies'?'reply':($key==='negative'?'flag':'inbox') }}" aria-hidden="true"></i>{{ $label }} @if(isset($inboxCounts[$key]))<span class="comms-count">{{ $inboxCounts[$key] }}</span>@endif</a>@endforeach</nav>
        <div class="comms-nav-foot"><strong>Una historia, todos los canales</strong><p>El correo, los números de WhatsApp y las redes conectadas quedan en el historial del representado.</p><a href="{{ route('communications.settings') }}">Configurar mi correo</a>@if($isAdministrator)<br><a href="{{ route('communications.channel-accounts') }}">Números y redes sociales</a>@endif</div>
    </aside>
    <section class="comms-list" aria-label="Conversaciones">
        <form method="GET" action="{{ route('communications.index') }}" class="comms-search"><input type="hidden" name="folder" value="{{ $folder }}">@foreach(request()->only(['account','channel','from','to']) as $key=>$value)<input type="hidden" name="{{ $key }}" value="{{ $value }}">@endforeach<label class="sr-only" for="comms-search">Buscar conversación</label><input id="comms-search" name="q" value="{{ request('q') }}" placeholder="Buscar nombre o correo"><button aria-label="Buscar"><i class="fas fa-search" aria-hidden="true"></i></button></form>
        <details class="mx-3 mb-3"><summary>Canal, cuenta y fechas</summary><form method="GET" class="pt-3 pb-3"><input type="hidden" name="folder" value="{{ $folder }}"><input type="hidden" name="q" value="{{ request('q') }}"><input type="hidden" name="account" value="{{ request('account') }}"><label for="comms-channel">Canal</label><select name="channel" id="comms-channel" class="form-control"><option value="">Todos los canales</option>@foreach($labels as $key=>$label)<option value="{{ $key }}" @selected(request('channel')===$key)>{{ $label }}</option>@endforeach</select><label for="comms-from" class="mt-2">Actividad desde</label><input type="date" name="from" id="comms-from" class="form-control" value="{{ request('from') }}"><label for="comms-to" class="mt-2">Hasta</label><input type="date" name="to" id="comms-to" class="form-control" value="{{ request('to') }}"><button class="btn btn-sm btn-outline-primary mt-2">Filtrar actividad</button></form>
        @if($channelAccounts->isNotEmpty())
        <form method="GET" action="{{ route('communications.index') }}" class="px-3 pb-3">
            <input type="hidden" name="folder" value="{{ $folder }}"><input type="hidden" name="q" value="{{ request('q') }}">
            <label for="comms-account">Número o cuenta</label>
            <select class="form-control" name="account" id="comms-account"><option value="">Todas las cuentas</option>@foreach($channelAccounts as $account)<option value="{{ $account['key'] }}" @selected(request('account')===$account['key'])>{{ $account['label'] }}</option>@endforeach</select>
            <button class="btn btn-sm btn-outline-primary mt-2">Filtrar cuenta</button>
        </form>
        @endif
        </details>
        <div class="comms-list-heading"><span>{{ $folderLabels[$folder] }}</span><strong>{{ $threads->total() }}</strong></div>
        @forelse($threads as $thread)
            @php
                $preview=$folder==='replies'?$thread->latestQuoteReply:$thread->latestMessage;
            @endphp
            <a class="comms-thread {{ $selected?->id===$thread->id?'is-active':'' }}" href="{{ route('communications.index',array_filter(array_merge(request()->only(['account','channel','from','to','q']),['thread'=>$thread->id,'folder'=>$folder]))) }}">
                <div class="comms-avatar">{{ mb_strtoupper(mb_substr($thread->client?->name ?: $thread->lead?->nombre ?: $thread->contact_name ?: '?',0,1)) }}</div>
                <div class="comms-thread-info"><strong>{{ $thread->client?->name ?: $thread->lead?->nombre ?: $thread->contact_name ?: 'Conversación sin vincular' }}</strong><small>{{ $labels[$thread->channel]??$thread->channel }} · {{ ($preview?->received_at ?: $preview?->sent_at ?: $thread->last_message_at)?->timezone('America/Caracas')->format('d/m H:i') }}</small><p>{{ \Illuminate\Support\Str::limit($preview?->body ?: 'Sin mensajes de texto',120) }}</p>
                    @if($folder==='replies' && $preview)<small>{{ $preview->quote?->quote_number }} · {{ $classes[$preview->classification]??'Pendiente de clasificar' }} · {{ $preview->handled_at?'Atendida':'Sin atender' }}</small>@endif
                </div>
                @if($thread->pending_count)<span class="comms-count" aria-label="{{ $thread->pending_count }} sin atender">{{ $thread->pending_count }}</span>@endif
            </a>
        @empty<div class="comms-empty"><i class="far fa-comments" aria-hidden="true"></i><p>No hay conversaciones en esta bandeja.</p></div>@endforelse
        <div class="p-3">{{ $threads->links() }}</div>
    </section>
    <section class="comms-detail" aria-label="Historial del representado">
        <div class="comms-contact-picker"><label for="comms-contact-search">Buscar representado o solicitante</label><input id="comms-contact-search" data-url="{{ route('communications.contacts') }}" placeholder="Escribe un nombre o correo" autocomplete="off"><div id="comms-contact-results" class="comms-results" role="list"></div></div>
        @if($selected || $client || $lead)
            <header class="comms-contact"><div><h2>{{ $currentName ?: 'Conversación pendiente de vincular' }}</h2><p>{{ $currentEmail }}</p></div>@if($client)<a class="btn btn-sm btn-outline-primary" href="{{ url('/users/'.$client->id.'/edit#mystatus') }}">Ver COS</a>@endif</header>
            <nav class="comms-channels" aria-label="Canales del representado">
                @foreach($labels as $channel=>$label)
                    @php
                        $available=$channels->get($channel,collect());
                        $enabled=$available->isNotEmpty() || ($channel==='email' && ($client || $lead || $selected?->channel==='email'));
                        $url=route('communications.index',array_filter(['client'=>$client?->id,'lead'=>$lead?->id]));
                    @endphp
                    @if($available->isNotEmpty())
                        @foreach($available as $channelThread)
                            @php
                                $accountKey=$channelThread->workspace_id && $channelThread->connection_id?app(\App\Services\CommunicationChannelAccounts::class)->key($channelThread->workspace_id,$channelThread->connection_id,$channel):null;
                                $accountLabel=$accountKey?($channelAccounts->get($accountKey)['label']??$label):$label;
                            @endphp
                            <a href="{{ route('communications.index',['thread'=>$channelThread->id]) }}" class="{{ $selected?->id===$channelThread->id?'is-active':'' }}"><i class="fas fa-{{ $icons[$channel] }}" aria-hidden="true"></i> {{ $accountLabel }}</a>
                        @endforeach
                    @elseif($enabled)<a href="{{ $url }}" class="{{ ($selected?->channel??'email')===$channel?'is-active':'' }}"><i class="fas fa-{{ $icons[$channel] }}" aria-hidden="true"></i> {{ $label }}</a>@else<span class="is-disabled" title="Conecta el canal y vincula su conversación en BrightBean"><i class="fas fa-{{ $icons[$channel] }}" aria-hidden="true"></i> {{ $label }}<small>Sin conectar</small></span>@endif
                @endforeach
            </nav>
            @if($isAdministrator && $selected && !$client && !$lead)
                <form method="POST" action="{{ route('communications.associate',$selected) }}" class="comms-associate">@csrf<strong>Vincular conversación</strong><p>Busca el contacto arriba y selecciona «Vincular» para mantener su historial y asignación.</p><input type="hidden" name="contact_kind" id="comms-associate-kind"><input type="hidden" name="contact_id" id="comms-associate-id"><button type="submit" class="btn btn-sm btn-outline-primary" id="comms-associate-button" disabled>Vincular contacto seleccionado</button></form>
            @endif
            <div class="comms-timeline" id="comms-timeline">
                @forelse($messages?->getCollection()->reverse() ?? [] as $entry)
                    <article class="comms-message {{ $entry->direction==='out'?'is-outgoing':'is-incoming' }} {{ in_array($entry->kind,['negative_alert','seller_notice'])?'is-internal':'' }}">
                        <div class="comms-message-meta"><strong>{{ $entry->direction==='in'?'Representado':(in_array($entry->kind,['negative_alert','seller_notice'])?'Aviso al equipo':($entry->senderAccount?->display_name ?: $entry->sender_email ?: 'Sefar Universal')) }}</strong><time>{{ ($entry->received_at ?: $entry->sent_at ?: $entry->created_at)?->timezone('America/Caracas')->format('d/m/Y H:i') }}</time></div>
                        @if($entry->subject)<h3>{{ $entry->subject }}</h3>@endif
                        @if($entry->quote)<a class="comms-quote" href="{{ route('crm.quotes.show',$entry->quote) }}">{{ $entry->quote->quote_number }}</a>@endif
                        @if($entry->status==='deleted')<p class="text-muted">Mensaje eliminado en el canal de origen.</p>@else<div class="comms-message-body">{!! nl2br(e($entry->body)) !!}</div>
                            @if(data_get($entry->headers,'has_attachments'))<p class="small text-muted mb-0 mt-2"><i class="fas fa-paperclip" aria-hidden="true"></i> Contiene archivos adjuntos. Puedes consultarlos en el buzón de respuestas.</p>@endif
                            @if(data_get($entry->headers,'content_unavailable'))<p class="small text-muted mb-0 mt-2">Respuesta recibida sin texto disponible. Revisa el mensaje original en el buzón.</p>@endif
                        @endif
                        <div class="comms-message-foot"><span>{{ $entry->direction==='in' && $entry->status!=='deleted'?'Recibido':($states[$entry->status]??$entry->status) }}</span>@if($entry->mailLog && isset($mailStates[$entry->mailLog->status]))<span>{{ $mailStates[$entry->mailLog->status] }}</span>@endif @if($entry->classification)<span class="comms-label {{ in_array($entry->classification,['negative','unsubscribe'])?'is-negative':'' }}">{{ $classes[$entry->classification]??$entry->classification }}</span>@endif
                            @if($entry->kind==='ai_reply')<span class="comms-label">Respuesta con IA</span>@endif
                            @if($entry->direction==='in' && $entry->classification!=='automatic')<span class="comms-label">{{ $entry->read_at?'Leído':'Sin leer' }}</span>@if($entry->responded_at)<span class="comms-label">Respondido</span>@endif @if($entry->attention_required && !$entry->handled_at)<span class="comms-label is-negative">Requiere atención</span>@endif @endif
                            @if($entry->direction==='in' && $entry->status!=='deleted')
                                @if(!$entry->handled_at)<form method="POST" action="{{ route('communications.handled',$entry) }}">@csrf<button class="comms-text-button">Marcar atendida</button></form>@else<span>Atendida</span>@endif
                                @if($entry->classification!=='automatic')<button type="button" class="comms-text-button comms-reply" data-id="{{ $entry->id }}" data-quote="{{ $entry->quote?->quote_number }}" data-subject="{{ \Illuminate\Support\Str::startsWith($entry->subject??'','Re:')?$entry->subject:'Re: '.($entry->subject ?: ($entry->quote ? 'Presupuesto '.$entry->quote->quote_number : 'Su consulta')) }}">Responder</button>@endif
                                @if(!$entry->attention_required)<form method="POST" action="{{ route('communications.attention',$entry) }}">@csrf<button class="comms-text-button">Requiere atención</button></form>@endif
                            @endif
                        </div>
                        @php $internalFollowup=$entry->relationLoaded('internalFollowup')?($entry->internalFollowup ?: $entry->quoteInternalFollowup):null; @endphp
                        @if($internalFollowup)<p class="mb-0 mt-2"><a href="{{ route('communications.followups.show',$internalFollowup) }}">Ver avisos internos y tarea</a></p>@endif
                    </article>
                @empty<div class="comms-empty"><i class="far fa-envelope" aria-hidden="true"></i><h3>Inicia la conversación</h3><p>Tu mensaje quedará guardado aquí junto con las respuestas del representado.</p></div>@endforelse
            </div>
            @if($messages && $messages->hasPages())<div class="p-3">{{ $messages->links() }}</div>@endif
            @if($isExternal)
                <div class="comms-compose" data-role-ai-private>
                    <strong>Historial importado de {{ $selected->external_source }}</strong>
                    <p class="mb-0">Los mensajes quedan registrados aquí. Para responder, utiliza la plataforma de origen.</p>
                </div>
            @else
            <form method="POST" action="{{ route('communications.send') }}" class="comms-compose" id="comms-compose">@csrf
                <input type="hidden" name="request_id" value="{{ $requestId }}"><input type="hidden" name="thread_id" value="{{ $selected?->id }}"><input type="hidden" name="client_id" value="{{ $client?->id }}"><input type="hidden" name="lead_id" value="{{ $lead?->id }}"><input type="hidden" name="reply_to_message_id" id="comms-reply-id">
                @if($isEmail && $hasUnsubscribe)<div class="comms-optout" role="note"><strong>Solicitud de no recibir correos</strong><span>Esta conversación registra una solicitud anterior de no recibir más correos. Revisa la preferencia del representado antes de enviar.</span></div>@endif
                @if($isEmail)@include('components.communication-sender',['account'=>$mailAccount,'id'=>'comms-sender'])@endif
                <div class="comms-sender">@unless($isEmail)<span>Canal: <strong>{{ $labels[$selected->channel]??$selected->channel }}</strong></span>@endunless<span id="comms-reply-label"></span></div>
                @if($isEmail)<label class="sr-only" for="comms-subject">Asunto</label><input id="comms-subject" name="subject" maxlength="180" placeholder="Asunto del correo" value="{{ old('subject') }}" required>@endif
                <label class="sr-only" for="comms-body">Mensaje</label><textarea id="comms-body" name="body" rows="5" maxlength="{{ $isEmail?12000:4000 }}" placeholder="Escribe un mensaje cercano, claro y directo…" required>{{ old('body') }}</textarea>
                @if($isEmail)@include('components.email-capture-picker',['target'=>'#comms-body'])@endif
                @if($isEmail && $selected)
                <div class="comms-ai" id="comms-ai" data-role-ai-private data-url="{{ route('communications.draft-ai',$selected) }}" data-default-id="{{ $aiDefault?->id }}" data-default-quote="{{ $aiDefault?->quote?->quote_number }}" data-default-subject="{{ $aiDefaultSubject }}">
                    <div class="comms-ai-heading"><div><strong>Respuesta con IA</strong><p>Usa el prompt general de Comunicaciones, el correo seleccionado y su historial. Revisa y edita el borrador antes de enviarlo.</p>@if($isAdministrator)<a href="{{ route('communications.settings') }}#communication-ai-settings">Editar prompt general</a>@endif</div><button type="button" class="btn btn-outline-primary btn-sm" id="comms-ai-generate"><i class="fas fa-magic" aria-hidden="true"></i> Redactar con IA</button></div>
                    <label for="comms-ai-instructions">¿Qué quieres comunicar? <span>(opcional)</span></label>
                    <input id="comms-ai-instructions" maxlength="1000" placeholder="Por ejemplo: agradecer su interés y ofrecer una llamada">
                    <small>El contexto se enviará a OpenRouter. Generar un borrador no envía ningún correo.</small>
                    <p class="comms-ai-status" id="comms-ai-status" role="status" aria-live="polite"></p>
                    <div class="comms-ai-preview" id="comms-ai-preview" hidden><strong>Borrador para revisar</strong><p id="comms-ai-preview-text"></p><button type="button" class="btn btn-sm btn-outline-primary" id="comms-ai-use">Usar y editar borrador</button></div>
                </div>
                @endif
                <div class="comms-compose-foot"><small>{{ $isEmail?'Se enviará con el diseño de Sefar Universal. Las respuestas llegarán a '.config('communications.reply_to').'.':'El mensaje se enviará por la cuenta seleccionada de esta conversación.' }}</small>@if($canCompose)<button class="btn btn-primary" type="submit"><i class="fas fa-paper-plane" aria-hidden="true"></i> Enviar mensaje</button>@else<a href="{{ route('communications.settings') }}" class="btn btn-primary">Configurar mi correo</a>@endif</div>
            </form>
            @endif
        @else<div class="comms-welcome"><div class="comms-welcome-icon"><i class="far fa-comments" aria-hidden="true"></i></div><h2>La conversación comienza aquí</h2><p>Selecciona una conversación o busca al representado para escribirle. Su historial reunirá los mensajes de los canales conectados.</p></div>@endif
    </section>
</div>
@stop
@section('js')<script src="{{ asset('js/communications.js') }}?v={{ filemtime(public_path('js/communications.js')) }}"></script>@stop
