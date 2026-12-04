<?php

namespace App\Jobs\Monday;

use App\Models\MondayWebhookEvent;
use App\Jobs\RecalculateCosAfterWebhook;
use App\Services\MondayCosWebhookTargets;
use App\Services\MondayMirrorService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\DB;

class ProcessMondayWebhookEventJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $timeout = 300;

    public int $tries = 5;

    public int $backoff = 60;

    public function __construct(public readonly int $eventId) {}

    public function handle(MondayMirrorService $mirror): void
    {
        $delivery = MondayWebhookEvent::find($this->eventId);
        if ($delivery === null || $delivery->status === 'completed') {
            return;
        }

        $delivery->update(['status' => 'processing', 'error_message' => null]);

        try {
            $event = (array) data_get($delivery->payload, 'event', []);
            $parentItemId = $event['newParentItemId']
                ?? $event['new_parent_item_id']
                ?? $event['parentItemId']
                ?? $event['parent_item_id']
                ?? $event['parentPulseId']
                ?? $event['parent_pulse_id']
                ?? null;

            $targets = app(MondayCosWebhookTargets::class);
            $userIds = $targets->userIds($event, $delivery->item_id ? (string) $delivery->item_id : null,
                $delivery->board_id ? (string) $delivery->board_id : null);
            foreach ($userIds as $userId) {
                $user = \App\Models\User::find($userId);
                if ($user) app(\App\Services\CosStatusChangeTracker::class)->prepare($user);
            }

            if ($delivery->item_id) {
                // Querying the current item state also resolves cross-board
                // moves safely when source and destination events arrive out
                // of order.
                $mirror->syncItem(
                    $delivery->item_id,
                    $delivery->board_id,
                    $parentItemId !== null ? (string) $parentItemId : null
                );
            } elseif ($delivery->board_id) {
                $mirror->syncBoard($delivery->board_id);
            }

            $userIds = array_values(array_unique(array_merge($userIds, $targets->userIds(
                $event,
                $delivery->item_id ? (string) $delivery->item_id : null,
                $delivery->board_id ? (string) $delivery->board_id : null
            ))));
            foreach ($userIds as $userId) {
                DB::afterCommit(fn () => RecalculateCosAfterWebhook::dispatch((int) $userId, 'monday'));
            }

            $delivery->update([
                'status' => 'completed',
                'processed_at' => now(),
            ]);
        } catch (\Throwable $e) {
            $delivery->update([
                'status' => 'failed',
                'error_message' => mb_substr($e->getMessage(), 0, 65000),
            ]);
            throw $e;
        }
    }

}
