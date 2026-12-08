<?php

namespace Tests\Feature;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class AutomationWebhookRetentionTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:']);
        DB::purge('sqlite');
        Http::preventStrayRequests();
        Mail::fake();
        Schema::create('automation_webhook_deliveries', function (Blueprint $table): void {
            $table->id(); $table->string('event_id'); $table->string('status'); $table->text('payload')->nullable();
            $table->timestamp('processed_at')->nullable(); $table->timestamps();
        });
        Schema::create('automation_runs', function (Blueprint $table): void {
            $table->id(); $table->string('trigger_event'); $table->string('status'); $table->json('context')->nullable();
            $table->timestamp('finished_at')->nullable(); $table->timestamps();
        });
    }

    public function test_preview_does_not_modify_data_and_write_preserves_idempotency_metadata_and_other_runs(): void
    {
        DB::table('automation_webhook_deliveries')->insert([
            ['id' => 1, 'event_id' => 'old', 'status' => 'accepted', 'payload' => 'encrypted-body', 'created_at' => now()->subDays(8)],
            ['id' => 2, 'event_id' => 'new', 'status' => 'accepted', 'payload' => 'encrypted-body', 'created_at' => now()],
        ]);
        $cipher = json_encode(['encrypted_webhook_context' => 'cipher']);
        foreach ([[1, 'webhook.source.event', 'completed', now()->subDays(31)],
            [2, 'webhook.source.event', 'completed', now()],
            [3, 'client.field_changed', 'completed', now()->subDays(31)],
            [4, 'webhook.source.event', 'running', now()->subDays(31)]] as [$id, $event, $status, $date]) {
            DB::table('automation_runs')->insert(['id' => $id, 'trigger_event' => $event, 'status' => $status, 'context' => $cipher, 'finished_at' => $date]);
        }
        $this->assertSame(0, Artisan::call('automations:expire-webhook-payloads'));
        $this->assertSame('encrypted-body', DB::table('automation_webhook_deliveries')->where('id', 1)->value('payload'));
        $this->assertSame($cipher, DB::table('automation_runs')->where('id', 1)->value('context'));
        $this->assertSame(0, Artisan::call('automations:expire-webhook-payloads', ['--write' => true]));
        $this->assertSame('expired', DB::table('automation_webhook_deliveries')->where('id', 1)->value('status'));
        $this->assertNull(DB::table('automation_webhook_deliveries')->where('id', 1)->value('payload'));
        $this->assertSame('old', DB::table('automation_webhook_deliveries')->where('id', 1)->value('event_id'));
        $this->assertSame('encrypted-body', DB::table('automation_webhook_deliveries')->where('id', 2)->value('payload'));
        $this->assertSame('[]', DB::table('automation_runs')->where('id', 1)->value('context'));
        foreach ([2, 3, 4] as $id) $this->assertSame($cipher, DB::table('automation_runs')->where('id', $id)->value('context'));
        $this->assertSame(0, Artisan::call('automations:expire-webhook-payloads', ['--write' => true]));
        $this->assertStringContainsString('Contextos de ejecuciones terminadas con más de 30 días: 0', Artisan::output());
        Http::assertNothingSent();
        Mail::assertNothingOutgoing();
    }

    public function test_queue_driver_is_asynchronous_and_does_not_depend_on_default_sync(): void
    {
        config(['queue.default' => 'sync']);
        $this->assertSame('database', config('queue.connections.automations.driver'));
        $this->assertSame('automation-webhooks', config('queue.connections.automations.queue'));
        $this->assertTrue(config('queue.connections.automations.after_commit'));
        $this->assertGreaterThan(60, config('queue.connections.automations.retry_after'));
    }
}
