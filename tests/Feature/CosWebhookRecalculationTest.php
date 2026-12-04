<?php

namespace Tests\Feature;

use App\Models\MondayBoard;
use App\Models\MondayItem;
use App\Models\MondayItemValue;
use App\Models\MondayWebhookEvent;
use App\Models\User;
use App\Jobs\Monday\ProcessMondayWebhookEventJob;
use App\Jobs\RecalculateCosAfterWebhook;
use App\Services\ClientCosSnapshotService;
use App\Services\HubspotCosFieldSyncService;
use App\Services\HubspotDealLocalSyncService;
use App\Services\HubspotService;
use App\Services\MondayCosWebhookTargets;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Bus;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class CosWebhookRecalculationTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->artisan('migrate', ['--path' => [
            'database/migrations/2014_10_12_000000_create_users_table.php',
            'database/migrations/2021_03_08_173429_create_permission_tables.php',
            'database/migrations/2026_10_27_180000_create_monday_mirror_tables.php',
        ]])->assertExitCode(0);
        Schema::table('users', function (Blueprint $table) {
            $table->string('monday_id')->nullable();
            $table->text('email_2')->nullable();
        });
        Role::findOrCreate('Cliente', 'web');
        Role::findOrCreate('Administrador', 'web');
        config(['app.url' => 'https://sefar.test']);
    }

    public function test_monday_webhook_targets_only_client_with_exact_local_tree_link(): void
    {
        $client = User::factory()->create(['passport' => 'P-42'])->assignRole('Cliente');
        $other = User::factory()->create(['passport' => 'P-43'])->assignRole('Administrador');
        MondayBoard::create(['id' => 'board-1', 'name' => 'Clients']);
        MondayItem::create(['id' => 'item-1', 'board_id' => 'board-1', 'name' => 'Client']);
        MondayItemValue::create(['item_id' => 'item-1', 'board_id' => 'board-1', 'monday_column_id' => 'link',
            'text' => 'https://sefar.test/tree/P-42?utm_source=monday', 'value' => ['url' => 'https://evil.test/tree/P-43']]);

        $ids = app(MondayCosWebhookTargets::class)->userIds([], 'item-1', null);
        $this->assertSame([$client->id], $ids);
        $this->assertNotContains($other->id, $ids);
    }

    public function test_board_delete_resolution_keeps_all_clients_in_the_affected_board(): void
    {
        $client = User::factory()->create()->assignRole('Cliente');
        MondayBoard::create(['id' => 'board-1', 'name' => 'Clients']);
        MondayItem::create(['id' => 'item-1', 'board_id' => 'board-1', 'name' => 'Client']);
        // The event's item ID is the explicit link used by Monday registration.
        $client->forceFill(['monday_id' => 'item-1'])->save();

        $this->assertSame([$client->id], app(MondayCosWebhookTargets::class)->userIds([], null, 'board-1'));
    }

    public function test_item_webhook_does_not_expand_to_other_clients_on_its_board(): void
    {
        $first = User::factory()->create()->assignRole('Cliente');
        $second = User::factory()->create()->assignRole('Cliente');
        MondayBoard::create(['id' => 'board-1', 'name' => 'Clients']);
        MondayItem::create(['id' => 'item-1', 'board_id' => 'board-1', 'name' => 'First']);
        MondayItem::create(['id' => 'item-2', 'board_id' => 'board-1', 'name' => 'Second']);
        $first->forceFill(['monday_id' => 'item-1'])->save();
        $second->forceFill(['monday_id' => 'item-2'])->save();

        $this->assertSame([$first->id], app(MondayCosWebhookTargets::class)->userIds([], 'item-1', 'board-1'));
    }

    public function test_item_job_dispatches_for_a_link_removed_during_sync_and_completed_delivery_is_a_noop(): void
    {
        Bus::fake();
        $client = User::factory()->create(['passport' => 'P-42'])->assignRole('Cliente');
        MondayBoard::create(['id' => 'board-1', 'name' => 'Clients']);
        MondayItem::create(['id' => 'item-1', 'board_id' => 'board-1', 'name' => 'Client']);
        MondayItemValue::create(['item_id' => 'item-1', 'board_id' => 'board-1', 'monday_column_id' => 'link',
            'text' => 'https://sefar.test/tree/P-42']);
        $delivery = MondayWebhookEvent::create(['event_key' => 'delivery-1', 'event_type' => 'change_column_value',
            'board_id' => 'board-1', 'item_id' => 'item-1', 'payload' => ['event' => []], 'status' => 'pending']);
        $this->mock(\App\Services\MondayMirrorService::class)->shouldReceive('syncItem')->once()->andReturnUsing(
            function () { MondayItemValue::where('item_id', 'item-1')->delete(); return null; }
        );

        (new ProcessMondayWebhookEventJob($delivery->id))->handle(app(\App\Services\MondayMirrorService::class));
        Bus::assertDispatched(RecalculateCosAfterWebhook::class, fn ($job) => $job->userId === $client->id && $job->source === 'monday');
        $this->assertSame('completed', $delivery->fresh()->status);

        Bus::fake();
        (new ProcessMondayWebhookEventJob($delivery->id))->handle(app(\App\Services\MondayMirrorService::class));
        Bus::assertNothingDispatched();
    }

    public function test_hubspot_cos_sync_notifies_only_when_explicitly_requested(): void
    {
        $client = User::factory()->create(['hs_id' => '123'])->assignRole('Cliente');
        $this->mock(HubspotService::class)->shouldReceive('webhookObject')->twice()->andReturn([
            'id' => '123', 'properties' => [],
        ]);
        $this->mock(HubspotDealLocalSyncService::class);
        $calls = [];
        $this->mock(ClientCosSnapshotService::class)->shouldReceive('rebuildLocal')->twice()->andReturnUsing(
            function (...$args) use (&$calls) { $calls[] = $args; return true; }
        );

        $service = app(HubspotCosFieldSyncService::class);
        $service->syncUser($client, false);
        $service->syncUser($client, false, null, true);

        $this->assertSame([[$client], [$client, true, 'hubspot']], $calls);
    }

    public function test_monday_delivery_recalculates_the_real_cos_saves_the_transition_and_queues_one_email(): void
    {
        $this->assertSame(':memory:', config('database.connections.sqlite.database'));
        \Illuminate\Support\Facades\Http::preventStrayRequests();
        \Illuminate\Support\Facades\Queue::fake();
        config(['cache.default' => 'array', 'services.monday.mirror_reads' => true, 'cos_notifications.enabled' => true]);
        $this->artisan('migrate', ['--path' => [
            'database/migrations/2025_01_07_115948_create_monday_data_table.php',
            'database/migrations/2025_12_10_093736_create_cos_table.php',
            'database/migrations/2025_12_10_093825_create_cos_fases_table.php',
            'database/migrations/2025_12_10_094020_create_cos_pasos_table.php',
            'database/migrations/2025_12_10_094047_create_cos_subfases_table.php',
            'database/migrations/2026_12_02_150000_create_cos_status_notification_tables.php',
        ]])->assertExitCode(0);
        Schema::table('users', function (Blueprint $table): void {
            $table->json('arraycos')->nullable();
            $table->timestamp('arraycos_expire')->nullable();
            $table->boolean('cosready')->default(false);
        });
        Schema::create('negocios', function (Blueprint $table): void {
            $table->id(); $table->unsignedBigInteger('user_id');
            $table->string('servicio_solicitado')->nullable(); $table->timestamps();
        });
        $cos = \App\Models\Cos::create(['nombre' => 'Española Sefardi']);
        $phase = \App\Models\CosFase::create(['cos_id' => $cos->id, 'numero' => 1, 'titulo' => 'genealogico']);
        $oldStep = \App\Models\CosPaso::create(['fase_id' => $phase->id, 'numero' => 6, 'titulo' => 'En genealogía']);
        $newStep = \App\Models\CosPaso::create(['fase_id' => $phase->id, 'numero' => 7, 'titulo' => 'Genealogía aprobada']);
        $client = User::factory()->create(['monday_id' => 'item-1', 'arraycos' => [[
            'servicio' => 'Española Sefardi', 'currentStepGen' => 5, 'currentStepJur' => -1,
        ]]]);
        \App\Models\Negocio::create(['user_id' => $client->id, 'servicio_solicitado' => 'Española Sefardi']);
        $this->mock(HubspotService::class);
        $this->mock(\App\Services\TeamleaderService::class);
        $this->mock(\App\Services\CosHelperService::class)->shouldReceive('get')->andReturn([
            'Española Sefardi' => ['genealogico' => [
                ['paso' => 6, 'nombre_corto' => 'En genealogía'],
                ['paso' => 7, 'nombre_corto' => 'Genealogía aprobada'],
            ], 'juridico' => []],
        ]);
        MondayBoard::create(['id' => 'board-1', 'name' => 'ANALISIS', 'state' => 'active', 'last_synced_at' => now()]);
        MondayItem::create(['id' => 'item-1', 'board_id' => 'board-1', 'name' => 'Expediente', 'state' => 'active', 'last_synced_at' => now()]);
        MondayItemValue::create(['item_id' => 'item-1', 'board_id' => 'board-1', 'monday_column_id' => 'men__desplegable', 'text' => 'Genealogía en proceso']);
        $this->mock(\App\Services\MondayMirrorService::class)->shouldReceive('syncItem')->once()->andReturnUsing(function (): void {
            MondayItemValue::where('item_id', 'item-1')->update(['text' => 'Genealogía aprobada']);
        });
        $delivery = MondayWebhookEvent::create(['event_key' => 'real-cos', 'event_type' => 'change_column_value',
            'board_id' => 'board-1', 'item_id' => 'item-1', 'payload' => ['event' => []], 'status' => 'pending']);
        (new ProcessMondayWebhookEventJob($delivery->id))->handle(app(\App\Services\MondayMirrorService::class));
        \Illuminate\Support\Facades\Queue::assertPushed(RecalculateCosAfterWebhook::class, fn ($job) => $job->userId === $client->id);
        $job = new RecalculateCosAfterWebhook($client->id, 'monday');
        $job->handle(app(ClientCosSnapshotService::class));
        $job->handle(app(ClientCosSnapshotService::class));
        $notification = \App\Models\CosStatusNotification::sole();
        $this->assertSame($oldStep->id, $notification->previous_status['paso_id']);
        $this->assertSame($newStep->id, $notification->current_status['paso_id']);
        $this->assertSame(6, $client->fresh()->arraycos[0]['currentStepGen']);
        \Illuminate\Support\Facades\Queue::assertPushed(\App\Jobs\SendCosStatusNotification::class, 1);
        \Illuminate\Support\Facades\Http::assertNothingSent();
    }
}
