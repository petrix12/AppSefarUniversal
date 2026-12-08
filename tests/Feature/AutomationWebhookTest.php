<?php

namespace Tests\Feature;

use App\Jobs\ProcessAutomationWebhook;
use App\Models\AutomationAction;
use App\Models\AutomationRule;
use App\Models\AutomationWebhookDelivery;
use App\Models\AutomationWebhookSource;
use App\Models\User;
use App\Services\AutomationWebhookService;
use App\Services\AutomationEngine;
use Illuminate\Support\Str;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class AutomationWebhookTest extends TestCase
{
    private object $automationMigration;
    private object $webhookMigration;

    protected function setUp(): void
    {
        parent::setUp();
        config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:', 'cache.default' => 'array']);
        DB::purge('sqlite');
        Schema::create('users', function (Blueprint $table) {
            $table->id(); $table->string('name'); $table->string('email')->nullable(); $table->string('password')->nullable();
            $table->string('hs_id')->nullable(); $table->unsignedBigInteger('owner_id')->nullable(); $table->timestamps();
        });
        Schema::create('tasks', function (Blueprint $table) {
            $table->id(); $table->unsignedBigInteger('user_id'); $table->unsignedBigInteger('contact_id');
            $table->string('title'); $table->text('description')->nullable(); $table->date('due_date');
            $table->string('status'); $table->unsignedBigInteger('created_by_user_id')->nullable();
            $table->boolean('skip_hubspot_reassignment')->default(false); $table->timestamps();
        });
        require_once database_path('migrations/2021_03_08_173429_create_permission_tables.php');
        (new \CreatePermissionTables())->up();
        Role::findOrCreate('Cliente');
        Role::findOrCreate('Empleado');
        $this->automationMigration = require database_path('migrations/2026_08_27_100000_create_automation_engine_tables.php');
        $this->automationMigration->up();
        $this->webhookMigration = require database_path('migrations/2026_12_08_090000_create_automation_webhook_tables.php');
        $this->webhookMigration->up();
        Queue::fake();
    }

    protected function tearDown(): void
    {
        $this->webhookMigration->down();
        $this->automationMigration->down();
        (new \CreatePermissionTables())->down();
        Schema::dropIfExists('tasks');
        Schema::dropIfExists('users');
        DB::disconnect('sqlite');
        parent::tearDown();
    }

    private function source(): AutomationWebhookSource
    {
        $id = DB::table('users')->insertGetId(['name' => 'Cliente de prueba', 'email' => 'client@example.test']);
        $client = User::findOrFail($id);
        $client->syncRoles(['Cliente']);

        return AutomationWebhookSource::create([
            'name' => 'CRM externo', 'source_key' => Str::repeat('s', 40), 'secret' => 'test-webhook-secret',
            'client_id' => $client->id, 'allowed_events' => ['contact.updated'], 'allowed_data_fields' => ['stage'],
            'is_enabled' => true, 'enabled_at' => now(),
        ]);
    }

    private function signature(AutomationWebhookSource $source, string $raw, string $timestamp, string $id): string
    {
        return hash_hmac('sha256', $timestamp."\n".$id."\n".$raw, 'test-webhook-secret');
    }

    public function test_valid_signed_webhook_is_encrypted_filtered_and_dispatched_once(): void
    {
        $source = $this->source();
        $raw = json_encode(['event' => 'contact.updated', 'data' => ['stage' => 'qualified', 'email' => 'sensitive@example.test']]);
        $timestamp = (string) now()->timestamp;
        $service = app(AutomationWebhookService::class);

        $service->accept($source, $raw, $timestamp, 'evt-1', $this->signature($source, $raw, $timestamp, 'evt-1'));
        $service->accept($source, $raw, $timestamp, 'evt-1', $this->signature($source, $raw, $timestamp, 'evt-1'));

        $this->assertSame(1, AutomationWebhookDelivery::count());
        $delivery = AutomationWebhookDelivery::firstOrFail();
        $this->assertSame(['data' => ['stage' => 'qualified']], $delivery->payload);
        $this->assertStringNotContainsString('qualified', DB::table('automation_webhook_deliveries')->value('payload'));
        $this->assertStringNotContainsString('test-webhook-secret', DB::table('automation_webhook_sources')->value('secret'));
        Queue::assertPushed(ProcessAutomationWebhook::class, 2);
        Queue::assertPushedOn('automation-webhooks', ProcessAutomationWebhook::class);
        Queue::assertPushed(ProcessAutomationWebhook::class, fn ($job) => $job->connection === 'automations');
    }

    public function test_http_ingress_accepts_anonymous_signed_call_and_rejects_bad_signature(): void
    {
        $source = $this->source();
        $raw = '{"event":"contact.updated","data":{}}';
        $timestamp = (string) now()->timestamp;
        $eventId = 'http-event-1';
        $headers = [
            'HTTP_X_AUTOMATION_TIMESTAMP' => $timestamp,
            'HTTP_X_AUTOMATION_EVENT_ID' => $eventId,
            'HTTP_X_AUTOMATION_SIGNATURE' => $this->signature($source, $raw, $timestamp, $eventId),
            'CONTENT_TYPE' => 'application/json',
            'HTTP_ACCEPT' => 'application/json',
        ];

        // Exercise the actual API middleware stack without disabling auth middleware.
        $this->call('POST', route('automation-webhooks.ingress', $source->source_key), [], [], [], $headers, $raw)
            ->assertStatus(202);
        $this->assertDatabaseHas('automation_webhook_deliveries', ['source_id' => $source->id, 'event_id' => $eventId]);

        $headers['HTTP_X_AUTOMATION_EVENT_ID'] = 'bad-signature';
        $headers['HTTP_X_AUTOMATION_SIGNATURE'] = 'invalid';
        $this->call('POST', route('automation-webhooks.ingress', $source->source_key), [], [], [], $headers, $raw)
            ->assertUnauthorized();
        $this->assertSame(1, AutomationWebhookDelivery::count());
    }

    public function test_invalid_signature_and_stale_timestamp_never_create_a_delivery(): void
    {
        $source = $this->source();
        $raw = '{"event":"contact.updated","data":{}}';
        $service = app(AutomationWebhookService::class);

        try { $service->accept($source, $raw, (string) now()->timestamp, 'evt-bad', 'invalid'); $this->fail('Expected invalid signature rejection.'); }
        catch (\Symfony\Component\HttpKernel\Exception\HttpException $exception) { $this->assertSame(401, $exception->getStatusCode()); }
        try { $service->accept($source, $raw, (string) (now()->timestamp - 1000), 'evt-old', 'invalid'); $this->fail('Expected stale timestamp rejection.'); }
        catch (\Symfony\Component\HttpKernel\Exception\HttpException $exception) { $this->assertSame(401, $exception->getStatusCode()); }

        $this->assertSame(0, AutomationWebhookDelivery::count());
        Queue::assertNothingPushed();
    }

    public function test_event_id_cannot_be_reused_with_a_different_body_and_empty_data_is_valid(): void
    {
        $source = $this->source();
        $timestamp = (string) now()->timestamp;
        $service = app(AutomationWebhookService::class);
        $raw = '{"event":"contact.updated","data":{}}';
        $service->accept($source, $raw, $timestamp, 'same-id', $this->signature($source, $raw, $timestamp, 'same-id'));
        $different = '{"event":"contact.updated","data":{"stage":"changed"}}';

        try {
            $service->accept($source, $different, $timestamp, 'same-id', $this->signature($source, $different, $timestamp, 'same-id'));
            $this->fail('Expected event ID conflict.');
        } catch (\Symfony\Component\HttpKernel\Exception\HttpException $exception) {
            $this->assertSame(409, $exception->getStatusCode());
        }
        $this->assertSame(1, AutomationWebhookDelivery::count());
        Queue::assertPushed(ProcessAutomationWebhook::class, 1);
    }

    public function test_disabled_source_and_changed_source_assignment_cannot_trigger_a_delivery(): void
    {
        $source = $this->source();
        $timestamp = (string) now()->timestamp;
        $raw = '{"event":"contact.updated","data":{}}';
        $service = app(AutomationWebhookService::class);

        $source->update(['is_enabled' => false]);
        try {
            $service->accept($source, $raw, $timestamp, 'disabled-id', $this->signature($source, $raw, $timestamp, 'disabled-id'));
            $this->fail('Expected disabled source rejection.');
        } catch (\Symfony\Component\HttpKernel\Exception\HttpException $exception) {
            $this->assertSame(404, $exception->getStatusCode());
        }

        $source->update(['is_enabled' => true]);
        $service->accept($source, $raw, $timestamp, 'changed-id', $this->signature($source, $raw, $timestamp, 'changed-id'));
        DB::table('automation_webhook_sources')->where('id', $source->id)->update(['allowed_data_fields' => json_encode(['stage', 'unexpected'])]);
        app(ProcessAutomationWebhook::class, ['deliveryId' => AutomationWebhookDelivery::firstOrFail()->id])
            ->handle(app(AutomationEngine::class), $service);

        $this->assertSame('rejected', AutomationWebhookDelivery::firstOrFail()->status);
        $this->assertNull(AutomationWebhookDelivery::firstOrFail()->payload);
        $this->assertSame(0, DB::table('automation_runs')->count());
    }

    public function test_job_rejects_source_disabled_after_accept_and_exhaustion_clears_payload(): void
    {
        $source = $this->source();
        $timestamp = (string) now()->timestamp;
        $raw = '{"event":"contact.updated","data":{"stage":"private value"}}';
        $service = app(AutomationWebhookService::class);
        $service->accept($source, $raw, $timestamp, 'disable-after-accept', $this->signature($source, $raw, $timestamp, 'disable-after-accept'));
        $delivery = AutomationWebhookDelivery::firstOrFail();
        $source->update(['is_enabled' => false]);
        (new ProcessAutomationWebhook($delivery->id))->handle(app(AutomationEngine::class), $service);
        $this->assertSame('rejected', $delivery->fresh()->status);
        $this->assertNull($delivery->fresh()->payload);

        $source->update(['is_enabled' => true]);
        $service->accept($source, $raw, $timestamp, 'exhausted', $this->signature($source, $raw, $timestamp, 'exhausted'));
        $failedDelivery = AutomationWebhookDelivery::where('event_id', 'exhausted')->firstOrFail();
        (new ProcessAutomationWebhook($failedDelivery->id))->failed(new \RuntimeException('private value'));
        $this->assertSame('failed', $failedDelivery->fresh()->status);
        $this->assertSame('RuntimeException', $failedDelivery->fresh()->failure_code);
        $this->assertNull($failedDelivery->fresh()->payload);
        $this->assertStringNotContainsString('private value', json_encode($failedDelivery->fresh()->getAttributes()));
    }

    public function test_webhook_run_context_is_encrypted_at_rest_and_action_interpolates_it(): void
    {
        $source = $this->source();
        $ownerId = DB::table('users')->insertGetId(['name' => 'Advisor', 'email' => 'advisor@example.test']);
        $owner = User::findOrFail($ownerId);
        $owner->syncRoles(['Empleado']);
        $client = User::findOrFail($source->client_id);
        $client->update(['owner_id' => $owner->id]);
        AutomationRule::create([
            'name' => 'Sensitive webhook', 'entity_type' => 'client', 'trigger_type' => 'event',
            'trigger_event' => 'webhook.'.$source->source_key.'.contact.updated',
        ])->actions()->create([
            'position' => 0, 'action_type' => 'create_task',
            'config' => ['assignee' => 'owner', 'title' => 'Stage {{webhook.data.stage}}'],
        ]);
        $raw = '{"event":"contact.updated","data":{"stage":"private-stage-91"}}';
        $timestamp = (string) now()->timestamp;
        $service = app(AutomationWebhookService::class);
        $service->accept($source, $raw, $timestamp, 'encrypted-context', $this->signature($source, $raw, $timestamp, 'encrypted-context'));
        (new ProcessAutomationWebhook(AutomationWebhookDelivery::where('event_id', 'encrypted-context')->value('id')))
            ->handle(app(AutomationEngine::class), $service);

        $storedContext = DB::table('automation_runs')->value('context');
        $this->assertStringNotContainsString('private-stage-91', $storedContext);
        $run = \App\Models\AutomationRun::firstOrFail();
        $this->assertSame('private-stage-91', data_get($run->context, 'encrypted_webhook_context')
            ? json_decode(\Illuminate\Support\Facades\Crypt::decryptString($run->context['encrypted_webhook_context']), true)['data']['stage']
            : null);

        app(AutomationEngine::class)->processDueRuns();
        $this->assertDatabaseHas('tasks', ['title' => 'Stage private-stage-91']);
        $this->assertStringNotContainsString('private-stage-91', DB::table('automation_runs')->value('context'));
    }

    public function test_dry_run_matches_actions_without_creating_runs_or_executing_them(): void
    {
        $source = $this->source();
        $rule = AutomationRule::create(['name' => 'Webhook rule', 'entity_type' => 'client', 'trigger_type' => 'event', 'trigger_event' => 'webhook.'.Str::repeat('s', 40).'.contact.updated', 'conditions' => ['all' => [['path' => 'webhook.data.stage', 'operator' => 'equals', 'value' => 'qualified']]]]);
        AutomationAction::create(['automation_rule_id' => $rule->id, 'position' => 0, 'action_type' => 'create_task', 'config' => ['title' => 'Follow up']]);

        $matches = app(AutomationWebhookService::class)->dryRun($source, 'contact.updated', ['stage' => 'qualified', 'email' => 'ignored@example.test']);

        $this->assertSame([[
            'rule' => 'Webhook rule',
            'is_active' => true,
            'would_run' => true,
            'actions' => [['type' => 'create_task', 'delay_minutes' => 0, 'is_active' => true]],
        ]], $matches);
        $this->assertSame(0, DB::table('automation_runs')->count());
        Queue::assertNothingPushed();
    }

    public function test_dry_run_applies_the_same_scalar_filter_as_webhook_ingress(): void
    {
        $source = $this->source();
        $source->update(['allowed_data_fields' => ['details']]);
        AutomationRule::create([
            'name' => 'Nested payload rule', 'entity_type' => 'client', 'trigger_type' => 'event',
            'trigger_event' => 'webhook.'.$source->source_key.'.contact.updated',
            'conditions' => ['all' => [['path' => 'webhook.data.details.email', 'operator' => 'exists']]],
        ]);

        $matches = app(AutomationWebhookService::class)->dryRun($source, 'contact.updated', ['details' => ['email' => 'private@example.test']]);

        $this->assertSame([], $matches);
        $this->assertSame(0, DB::table('automation_runs')->count());
    }

    public function test_dry_run_uses_engine_greater_than_and_client_owner_context_and_shows_paused_draft(): void
    {
        $source = $this->source();
        $source->update(['allowed_data_fields' => ['stage', 'score']]);
        $client = User::findOrFail($source->client_id);
        $client->update(['owner_id' => 77]);
        $rule = AutomationRule::create([
            'name' => 'Paused rule', 'entity_type' => 'client', 'trigger_type' => 'event',
            'trigger_event' => 'webhook.'.Str::repeat('s', 40).'.contact.updated', 'is_active' => false,
            'conditions' => ['all' => [
                ['path' => 'webhook.data.score', 'operator' => 'greater_than', 'value' => 5],
                ['path' => 'client.owner_id', 'operator' => 'equals', 'value' => 77],
            ]],
        ]);
        AutomationAction::create(['automation_rule_id' => $rule->id, 'position' => 0, 'action_type' => 'create_task']);

        $matches = app(AutomationWebhookService::class)->dryRun($source, 'contact.updated', ['score' => 8]);

        $this->assertSame(false, $matches[0]['is_active']);
        $this->assertSame(false, $matches[0]['would_run']);
        $this->assertSame(0, DB::table('automation_runs')->count());
        Queue::assertNothingPushed();
    }
    public function test_disabling_source_after_job_processing_prevents_already_scheduled_actions(): void
    {
        $source = $this->source();
        $rule = AutomationRule::create([
            'name' => 'Stop scheduled webhook actions', 'entity_type' => 'client', 'trigger_type' => 'event',
            'trigger_event' => app(AutomationWebhookService::class)->eventName($source, 'contact.updated'),
        ]);
        $rule->actions()->create(['position' => 0, 'action_type' => 'create_task', 'config' => ['title' => 'Must not run']]);
        $raw = '{"event":"contact.updated","data":{}}';
        $timestamp = (string) now()->timestamp;
        $service = app(AutomationWebhookService::class);
        $service->accept($source, $raw, $timestamp, 'revoked-before-action', $this->signature($source, $raw, $timestamp, 'revoked-before-action'));
        (new ProcessAutomationWebhook(AutomationWebhookDelivery::firstOrFail()->id))->handle(app(AutomationEngine::class), $service);
        $this->assertSame(1, DB::table('automation_runs')->count());
        $source->update(['is_enabled' => false]);
        $result = app(AutomationEngine::class)->processDueRuns();
        $this->assertSame(1, $result['skipped']);
        $this->assertSame(0, DB::table('tasks')->count());
    }

}
