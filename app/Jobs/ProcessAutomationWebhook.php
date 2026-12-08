<?php

namespace App\Jobs;

use App\Models\AutomationWebhookDelivery;
use App\Models\User;
use App\Services\AutomationEngine;
use App\Services\AutomationWebhookService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\DB;
use Throwable;

class ProcessAutomationWebhook implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 3;
    public int $timeout = 30;
    public array $backoff = [10, 60];

    public function __construct(public int $deliveryId) {}

    public function handle(AutomationEngine $engine, AutomationWebhookService $service): void
    {
        DB::transaction(function () use ($engine, $service): void {
            $delivery = AutomationWebhookDelivery::query()->lockForUpdate()->find($this->deliveryId);
            if (! $delivery || $delivery->status !== 'accepted') return;

            $source = $delivery->source;
            $client = $delivery->client_id_snapshot ? User::query()->clients()->find($delivery->client_id_snapshot) : null;
            if (! $source || ! $source->is_enabled || ! $client
                || ! in_array($delivery->event_name, $source->allowed_events ?? [], true)
                || ! hash_equals($delivery->config_hash, $service->configFingerprint($source))) {
                $delivery->update(['status' => 'rejected', 'payload' => null, 'processed_at' => now()]);
                return;
            }

            $payload = $delivery->payload ?? [];
            $engine->trigger(
                $service->eventName($source, $delivery->event_name),
                $client,
                ['webhook' => ['data' => $payload['data'] ?? [], 'source_id' => $source->id, 'config_hash' => $delivery->config_hash]],
                'webhook:'.$source->id.':'.$delivery->event_id,
            );
            $delivery->update(['status' => 'processed', 'payload' => null, 'processed_at' => now()]);
        });
    }

    public function failed(Throwable $exception): void
    {
        AutomationWebhookDelivery::query()
            ->whereKey($this->deliveryId)
            ->where('status', 'accepted')
            ->update([
                'status' => 'failed',
                'failure_code' => class_basename($exception),
                'payload' => null,
                'processed_at' => now(),
            ]);
    }
}
