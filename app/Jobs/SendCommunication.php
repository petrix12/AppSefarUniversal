<?php
namespace App\Jobs;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\{InteractsWithQueue,SerializesModels};
class SendCommunication implements ShouldQueue
{
    use Dispatchable,InteractsWithQueue,Queueable,SerializesModels;
    public int $tries=1;
    public function __construct(public int $messageId) {}
    public function handle(): void { app(\App\Services\CommunicationService::class)->send(\App\Models\CommunicationMessage::findOrFail($this->messageId)); }
}
