<?php

namespace App\Services;

use App\Jobs\ProcessAutomationWebhook;
use App\Models\AutomationWebhookDelivery;
use App\Models\AutomationWebhookSource;
use App\Models\User;
use Illuminate\Support\Facades\DB;

class AutomationWebhookService
{
    public const MAX_BODY_BYTES = 16384;
    public const REPLAY_WINDOW_SECONDS = 300;

    public function accept(AutomationWebhookSource $source, string $rawBody, string $timestamp, string $eventId, string $signature): bool
    {
        abort_unless($source->is_enabled, 404);
        abort_if(strlen($rawBody) > self::MAX_BODY_BYTES, 413);
        abort_unless(ctype_digit($timestamp) && abs(now()->timestamp - (int) $timestamp) <= self::REPLAY_WINDOW_SECONDS, 401);
        abort_unless(preg_match('/^[A-Za-z0-9._:-]{1,100}$/', $eventId) === 1, 400);

        $expected = hash_hmac('sha256', $timestamp."\n".$eventId."\n".$rawBody, $source->secret);
        abort_unless(hash_equals($expected, strtolower(preg_replace('/^sha256=/i', '', $signature))), 401);

        try {
            $body = json_decode($rawBody, true, 16, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            abort(400);
        }

        $event = $body['event'] ?? null;
        abort_unless(is_string($event) && in_array($event, $source->allowed_events ?? [], true), 422);
        $data = $body['data'] ?? [];
        abort_unless(is_array($data) && ($data === [] || ! array_is_list($data)), 422);
        $data = $this->normalizeData($source, $data);
        $payloadHash = hash('sha256', $rawBody);

        $delivery = DB::transaction(function () use ($source, $event, $eventId, $data, $payloadHash) {
            $delivery = AutomationWebhookDelivery::firstOrCreate([
                'source_id' => $source->id,
                'event_id' => $eventId,
            ], [
                'event_name' => $event,
                'client_id_snapshot' => $source->client_id,
                'config_hash' => $this->configFingerprint($source),
                'payload_hash' => $payloadHash,
                'payload' => ['data' => $data],
                'status' => 'accepted',
            ]);
            abort_unless($delivery->event_name === $event && hash_equals($delivery->payload_hash, $payloadHash), 409);
            return $delivery;
        });

        // Provider retries can recover an accepted delivery if queue dispatch
        // failed after commit. Engine event keys make duplicate jobs safe.
        if ($delivery->status === 'accepted') {
            ProcessAutomationWebhook::dispatch($delivery->id)
                ->onConnection('automations')
                ->onQueue('automation-webhooks')
                ->afterCommit();
        }

        return true;
    }

    /** Dry-run delegates condition evaluation to the engine and never creates runs or performs actions. */
    public function dryRun(AutomationWebhookSource $source, string $event, array $data = [], ?AutomationEngine $engine = null): array
    {
        abort_unless(in_array($event, $source->allowed_events ?? [], true), 422);
        $client = $source->client_id ? User::query()->clients()->find($source->client_id) : null;
        abort_unless($client, 422);
        $data = $this->normalizeData($source, $data);
        return ($engine ?? app(AutomationEngine::class))->previewTrigger(
            $this->eventName($source, $event),
            $client,
            ['webhook' => ['data' => $data]],
        );
    }

    public function eventName(AutomationWebhookSource $source, string $event): string
    {
        return 'webhook.'.$source->source_key.'.'.$event;
    }

    public function normalizeData(AutomationWebhookSource $source, array $data): array
    {
        $data = array_intersect_key($data, array_flip($source->allowed_data_fields ?? []));
        return array_filter($data, fn ($value) => is_scalar($value) || $value === null);
    }

    public function configFingerprint(AutomationWebhookSource $source): string
    {
        $config = [
            'client_id' => (int) $source->client_id,
            'allowed_events' => array_values($source->allowed_events ?? []),
            'allowed_data_fields' => array_values($source->allowed_data_fields ?? []),
        ];
        sort($config['allowed_events']);
        sort($config['allowed_data_fields']);
        return hash('sha256', json_encode($config, JSON_THROW_ON_ERROR));
    }

}
