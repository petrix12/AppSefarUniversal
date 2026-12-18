@if((int)$user->getAttribute('unread_message_count')>0)
    <a href="{{ route('communications.index',['thread'=>$user->first_unread_thread_id,'folder'=>'unread']) }}" class="badge badge-warning my-1" title="Abrir mensajes pendientes de lectura">
        <i class="fas fa-envelope" aria-hidden="true"></i> {{ $user->unread_message_count }} {{ (int)$user->unread_message_count===1?'mensaje sin leer':'mensajes sin leer' }}
    </a>
@endif
