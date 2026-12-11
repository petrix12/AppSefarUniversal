<?php

namespace App\Services;

use App\Models\{CommunicationThread, Setting, User};
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\{Crypt, Schema};

class CommunicationChannelAccounts
{
    public function key(string $workspace, string $connection, string $channel): string
    {
        return hash('sha256', $workspace.'|'.$connection.'|'.$channel);
    }

    public function forUser(User $actor): Collection
    {
        if (! Schema::hasTable('communication_threads')) return collect();
        $rows=app(CommunicationAccess::class)->scope(CommunicationThread::query(),$actor)
            ->whereNotNull('workspace_id')->whereNotNull('connection_id')
            ->select('workspace_id','connection_id','channel')->selectRaw('COUNT(*) as thread_count, MAX(last_message_at) as last_message_at')
            ->groupBy('workspace_id','connection_id','channel')->orderByDesc('last_message_at')->get();
        $keys=$rows->map(fn ($row)=>'communications.channel_label.'.$this->key($row->workspace_id,$row->connection_id,$row->channel));
        $labels=Schema::hasTable('settings')?Setting::whereIn('key',$keys)->pluck('value','key'):collect();
        $qrIds=$rows->where('workspace_id',WhatsappQrMessaging::WORKSPACE)->where('channel','whatsapp')->pluck('connection_id');
        $qrLabels=Schema::hasTable('whatsapp_qr_accounts')?\App\Models\WhatsappQrAccount::whereIn('uuid',$qrIds)->pluck('label','uuid'):collect();
        return $rows->map(function ($row) use ($labels,$qrLabels) {
            $key=$this->key($row->workspace_id,$row->connection_id,$row->channel);
            $label=null;
            try { if ($labels->has('communications.channel_label.'.$key)) $label=Crypt::decryptString($labels['communications.channel_label.'.$key]); }
            catch (\Illuminate\Contracts\Encryption\DecryptException $exception) { /* Keep the account identifiable if its alias needs re-entry. */ }
            $qrLabel=$row->workspace_id===WhatsappQrMessaging::WORKSPACE?$qrLabels->get($row->connection_id):null;
            return ['key'=>$key,'label'=>$label ?: ($qrLabel ?: (config('communications.channels.'.$row->channel,$row->channel).' · '.substr($row->connection_id,-8))),
                'workspace_id'=>$row->workspace_id,'connection_id'=>$row->connection_id,'channel'=>$row->channel,
                'thread_count'=>(int)$row->thread_count,'last_message_at'=>$row->last_message_at];
        })->keyBy('key');
    }
}
