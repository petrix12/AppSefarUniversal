<?php

namespace App\Http\Controllers;

use App\Models\{CommunicationMailAccount, CommunicationMessage, CommunicationThread, User};
use App\Services\{CommunicationAccess, CommunicationService};
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

class ClientCommunicationController extends Controller
{
    public function __construct(private CommunicationAccess $access, private CommunicationService $communications) {}

    private function authorizeClient(Request $request, User $client): void
    {
        abort_unless($this->access->client($request->user(), $client), 404);
    }

    private function thread(User $client, int $threadId): CommunicationThread
    {
        return CommunicationThread::where('client_id', $client->id)->whereKey($threadId)->firstOrFail();
    }

    public function listing(Request $request, User $user)
    {
        $this->authorizeClient($request, $user);
        abort_unless($this->communications->ready(), 503, 'Aplica la migración de comunicaciones para abrir la bandeja.');
        $cosCommunicationThreads = CommunicationThread::where('client_id', $user->id)
            ->with('latestMessage')
            ->withCount(['messages as pending_count' => fn ($query) => $query->where('direction', 'in')->whereNull('handled_at')->where('status', '!=', 'deleted')])
            ->orderByDesc('last_message_at')->get();
        $cosCommunicationThread = $request->filled('thread')
            ? $this->thread($user, (int) $request->input('thread'))
            : $cosCommunicationThreads->first();
        $cosCommunicationMessages = $cosCommunicationThread
            ? $cosCommunicationThread->messages()->with('senderAccount:id,email,display_name')->orderBy('id')->get()
            : collect();
        if ($cosCommunicationThread) app(\App\Services\CommunicationInbox::class)->read($cosCommunicationMessages,$request->user());
        $cosCommunicationAccount = CommunicationMailAccount::where('user_id', $request->user()->id)->first();
        $cosCommunicationsAllowed = true;
        return response()->view('crud.users.partials.communications-inbox', compact(
            'cosCommunicationsAllowed',
            'user', 'cosCommunicationThreads', 'cosCommunicationThread', 'cosCommunicationMessages', 'cosCommunicationAccount'
        ))->header('Cache-Control', 'private, no-store');
    }

    public function send(Request $request, User $user)
    {
        $this->authorizeClient($request, $user);
        $data = $request->validate([
            'request_id' => 'required|uuid', 'thread_id' => 'nullable|integer|min:1',
            'subject' => 'nullable|string|max:180', 'body' => 'required|string|max:12000',
            'reply_to_message_id' => 'nullable|integer|min:1', 'sender' => 'nullable|in:personal,app',
        ]);
        $thread = !empty($data['thread_id'])
            ? $this->thread($user, (int) $data['thread_id'])
            : $this->communications->emailThread($user);
        abort_unless($thread->channel === 'email', 422, 'Desde COS solo se pueden iniciar conversaciones por correo.');
        abort_if(filled($thread->external_source), 422, 'Este historial se importa desde una plataforma externa. Responde desde su plataforma de origen.');

        $sender=$data['sender']??'personal';
        $account=app(\App\Services\SharedCommunicationMail::class)->accountFor($request->user(),$sender);
        if (blank($data['subject'] ?? '')) throw ValidationException::withMessages(['subject' => 'Escribe el asunto del correo.']);
        $recipient = $user->email;
        if (!filter_var($recipient, FILTER_VALIDATE_EMAIL)) throw ValidationException::withMessages(['body' => 'Este contacto necesita un correo válido.']);
        if ($thread->contact_email !== $recipient) $thread->update(['contact_email' => $recipient]);
        $parent = !empty($data['reply_to_message_id'])
            ? $thread->messages()->whereKey($data['reply_to_message_id'])->where('direction', 'in')->firstOrFail()
            : $thread->latestIncoming()->whereNull('handled_at')->first();
        $body = trim(\App\Support\RepresentedLanguage::label($data['body']));
        if ($body === '') throw ValidationException::withMessages(['body' => 'Escribe el mensaje.']);
        $message = $this->communications->enqueue($thread, [
            'created_by' => $request->user()->id, 'subject' => $data['subject'], 'body' => $body,
            'sender_account_id' => $account?->id, 'reply_to_message_id' => $parent?->id,
            'quote_id' => $parent?->quote_id, 'headers' => ['in_reply_to' => $parent?->provider_message_id,'sender'=>$sender],
        ], 'manual:' . $request->user()->id . ':' . $data['request_id']);
        abort_unless((int)$message->created_by===(int)$request->user()->id && (int) $message->thread_id === (int) $thread->id && $message->body === $body && $message->subject === $data['subject']
            && (int)$message->sender_account_id===(int)$account?->id && data_get($message->headers,'sender','personal')===$sender, 409, 'El envío ya fue utilizado para otro mensaje.');
        \App\Jobs\SendCommunication::dispatchAfterResponse($message->id);
        return redirect()->to(route('crud.users.edit', $user) . '#client-communications-panel')->with('success', 'Mensaje en cola.');
    }

    public function handled(Request $request, User $user, CommunicationMessage $message)
    {
        $this->authorizeClient($request, $user);
        abort_unless($message->thread()->where('client_id', $user->id)->exists(), 404);
        abort_unless($message->direction === 'in', 422);
        $fields=['handled_at'=>now(),'handled_by'=>$request->user()->id];
        if (app(\App\Services\CommunicationInbox::class)->ready()) $fields+=['read_at'=>$message->read_at ?: now(),'read_by'=>$message->read_by ?: $request->user()->id,'attention_required'=>false];
        $message->forceFill($fields)->save();
        return redirect()->to(route('crud.users.edit', $user) . '#client-communications-panel')->with('success', 'Respuesta marcada como atendida.');
    }
}
