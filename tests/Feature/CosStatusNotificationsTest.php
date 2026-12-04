<?php

namespace Tests\Feature;

use App\Jobs\{RecalculateCosAfterWebhook, SendCosStatusNotification};
use App\Mail\CosStatusChangedMail;
use App\Models\{Cos, CosFase, CosPaso, CosSubfase, CosStatusNotification, CosStatusState, User};
use App\Services\{ClientCosSnapshotService, CosStatusCatalog, CosStatusChangeTracker, CosStatusEmailTemplates, EmailDeliveryPolicy};
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\{DB, Http, Mail, Queue, Schema};
use Spatie\Permission\Models\{Permission, Role};
use Tests\TestCase;

class CosStatusNotificationsTest extends TestCase
{
    use \Tests\Concerns\RegistrationSchema;

    private Cos $cos;
    private CosFase $phase;
    private CosPaso $initial;
    private CosPaso $approved;

    protected function setUp(): void
    {
        parent::setUp();
        $this->assertSame(':memory:', config('database.connections.sqlite.database'));
        config([
            'cache.default' => 'array', 'session.driver' => 'array', 'cos_notifications.enabled' => true,
            'mail.from.address' => 'app@example.test', 'mail.from.name' => 'Sefar Universal',
        ]);
        Http::preventStrayRequests();
        Queue::fake();
        $this->createRegistrationSchema();
        Schema::table('users', function (Blueprint $table): void { $table->json('arraycos')->nullable(); });
        $this->artisan('migrate', ['--path' => [
            'database/migrations/2025_12_10_093736_create_cos_table.php',
            'database/migrations/2025_12_10_093825_create_cos_fases_table.php',
            'database/migrations/2025_12_10_094020_create_cos_pasos_table.php',
            'database/migrations/2025_12_10_094047_create_cos_subfases_table.php',
            'database/migrations/2026_11_27_190000_create_app_mail_logs_table.php',
            'database/migrations/2026_12_02_150000_create_cos_status_notification_tables.php',
            'database/migrations/2026_12_02_150100_create_cos_status_email_templates_table.php',
        ]])->assertExitCode(0);
        $this->cos = Cos::create(['nombre' => 'Española Sefardi']);
        $this->phase = CosFase::create(['cos_id' => $this->cos->id, 'numero' => 1, 'titulo' => 'genealogico']);
        $this->initial = CosPaso::create(['fase_id' => $this->phase->id, 'numero' => 6, 'titulo' => 'Investigación', 'nombre_corto' => 'Genealogía en proceso']);
        $this->approved = CosPaso::create(['fase_id' => $this->phase->id, 'numero' => 7, 'titulo' => 'Aprobación', 'nombre_corto' => 'Genealogía aprobada', 'promesa' => 'El equipo aprobó tu genealogía.']);
    }

    private function cosStatus(int $position = 5, string $service = 'Española Sefardi'): array
    {
        return ['servicio' => $service, 'currentStepGen' => $position, 'currentStepJur' => -1,
            'subproceso' => null, 'currentStepName' => 'Texto viejo de la caché', 'warning' => null];
    }

    private function client(array $attributes = []): User
    {
        $user = User::factory()->create($attributes + ['nombres' => 'María', 'apellidos' => 'Pérez', 'arraycos' => [$this->cosStatus()]]);
        $user->assignRole('Cliente');
        return $user;
    }

    private function record(User $user, array $statuses, bool $notify = true, string $source = 'hubspot'): void
    {
        DB::transaction(function () use ($user, $statuses, $notify, $source): void {
            $row = User::whereKey($user->id)->lockForUpdate()->firstOrFail();
            $before = $row->arraycos ?? [];
            $row->arraycos = $statuses;
            $row->saveQuietly();
            app(CosStatusChangeTracker::class)->record($row, $before, $statuses, $notify, $source);
        });
    }

    private function send(CosStatusNotification $notification): void
    {
        // APP_ENV=testing uses Laravel's in-memory mail transport, never SMTP or SES.
        config(['app_mail.original_mailer' => 'array']);
        (new SendCosStatusNotification($notification->id))->handle(
            app(CosStatusEmailTemplates::class), app(CosStatusCatalog::class), app(EmailDeliveryPolicy::class),
        );
    }

    private function mailLog(array $attributes): \App\Models\AppMailLog
    {
        return \App\Models\AppMailLog::create($attributes + [
            'provider' => 'default', 'from_email' => 'app@example.test',
            'recipients' => ['represented@example.test'], 'is_test' => false,
        ]);
    }

    public function test_changed_status_persists_the_latest_db_identity_and_queues_only_one_email_for_repeated_events(): void
    {
        $user = $this->client();
        $this->record($user, [$this->cosStatus(6)]);
        $this->record($user, [$this->cosStatus(6)], true, 'monday');
        $notification = CosStatusNotification::sole();
        $this->assertSame('Genealogía aprobada', $notification->current_status['status_name']);
        $this->assertSame('Genealogía en proceso', $notification->previous_status['status_name']);
        $this->assertSame($this->approved->id, $notification->current_status['paso_id']);
        $this->assertSame(6, $user->fresh()->arraycos[0]['currentStepGen']);
        $this->assertSame($notification->current_status, CosStatusState::sole()->statuses[$this->cos->id]);
        Queue::assertPushed(SendCosStatusNotification::class, 1);
        Http::assertNothingSent();
    }

    public function test_unchanged_status_and_copy_amount_or_order_changes_do_not_create_notifications(): void
    {
        $user = $this->client();
        $this->record($user, [$this->cosStatus()]);
        $state = CosStatusState::sole();
        $this->initial->update(['nombre_corto' => 'Título corregido', 'promesa' => 'Texto editado']);
        $this->record($user, [$this->cosStatus() + ['amount' => 300, 'progress' => 90]]);
        $this->assertSame($state->revision, CosStatusState::sole()->revision);
        $this->assertDatabaseCount('cos_status_notifications', 0);
        Queue::assertNotPushed(SendCosStatusNotification::class);
    }

    public function test_first_snapshot_and_manual_backfill_only_establish_a_baseline(): void
    {
        $user = $this->client(['arraycos' => []]);
        $this->record($user, [$this->cosStatus()]);
        $this->record($user, [$this->cosStatus(6)], false, 'backfill');
        $this->assertSame(6, $user->fresh()->arraycos[0]['currentStepGen']);
        $this->assertDatabaseCount('cos_status_notifications', 0);
        Queue::assertNotPushed(SendCosStatusNotification::class);
    }

    public function test_a_silent_page_refresh_cannot_consume_a_waiting_webhook_transition(): void
    {
        $user = $this->client();
        app(CosStatusChangeTracker::class)->prepare($user);
        // A page worker can finish after the provider changes its mirror, but before its COS job.
        $this->record($user, [$this->cosStatus(6)], false, 'snapshot');
        $this->assertSame($this->initial->id, CosStatusState::sole()->statuses[$this->cos->id]['paso_id']);
        $this->record($user, [$this->cosStatus(6)]);
        $this->assertSame($this->initial->id, CosStatusNotification::sole()->previous_status['paso_id']);
        $this->assertSame($this->approved->id, CosStatusNotification::sole()->current_status['paso_id']);
        Queue::assertPushed(SendCosStatusNotification::class, 1);
    }

    public function test_disabling_notifications_still_stores_the_latest_status_without_replaying_it_later(): void
    {
        $user = $this->client();
        config(['cos_notifications.enabled' => false]);
        $this->record($user, [$this->cosStatus(6)]);
        $this->assertSame($this->approved->id, CosStatusState::sole()->statuses[$this->cos->id]['paso_id']);
        config(['cos_notifications.enabled' => true]);
        $this->record($user, [$this->cosStatus(6)]);
        $this->assertDatabaseCount('cos_status_notifications', 0);
        Queue::assertNotPushed(SendCosStatusNotification::class);
    }

    public function test_subphase_changes_use_database_ids_and_names(): void
    {
        $first = CosSubfase::create(['paso_id' => $this->initial->id, 'titulo' => 'Análisis inicial']);
        $second = CosSubfase::create(['paso_id' => $this->initial->id, 'titulo' => 'Comprobación documental']);
        $user = $this->client(['arraycos' => [array_replace($this->cosStatus(), ['subproceso' => 0])]]);
        $this->record($user, [array_replace($this->cosStatus(), ['subproceso' => 1])]);
        $notification = CosStatusNotification::sole();
        $this->assertSame($first->id, $notification->previous_status['subfase_id']);
        $this->assertSame($second->id, $notification->current_status['subfase_id']);
        $this->assertSame('Comprobación documental', $notification->current_status['status_name']);
    }

    public function test_pending_intermediate_status_is_not_sent_when_the_process_has_moved_again(): void
    {
        $user = $this->client();
        $this->record($user, [$this->cosStatus(6)]);
        $old = CosStatusNotification::sole();
        $this->record($user, [$this->cosStatus()]);
        $this->send($old);
        $this->assertSame('superseded', $old->fresh()->status);
        $this->assertNull($old->fresh()->sent_at);
    }

    public function test_returning_to_the_same_status_is_a_new_transition_and_does_not_reuse_an_old_email(): void
    {
        $user = $this->client();
        $this->record($user, [$this->cosStatus(6)]);
        $old = CosStatusNotification::sole();
        $this->record($user, [$this->cosStatus()]);
        $this->record($user, [$this->cosStatus(6)]);
        $this->send($old);
        $this->assertSame('superseded', $old->fresh()->status);
        $this->assertDatabaseCount('cos_status_notifications', 3);
        $this->send(CosStatusNotification::latest('id')->first());
        $this->assertSame(1, CosStatusNotification::where('status', 'sent')->count());
    }

    public function test_sender_sends_the_default_branded_template_only_once(): void
    {
        $user = $this->client();
        $this->record($user, [$this->cosStatus(6)]);
        $notification = CosStatusNotification::sole();
        $this->send($notification);
        $this->send($notification);
        $this->assertSame('sent', $notification->fresh()->status);
        $this->assertSame(1, $notification->fresh()->attempts);
        $this->assertSame($user->email, $notification->fresh()->recipient);
        $this->assertNotNull($notification->fresh()->app_mail_log_id);
        $this->assertSame('accepted', $notification->fresh()->mailLog->status);
        $mail = new CosStatusChangedMail($notification->id, app(CosStatusEmailTemplates::class)->render($user, $notification->current_status, $notification->previous_status));
        $html = $mail->render();
        $this->assertStringContainsString('Genealogía aprobada', $html);
        $this->assertStringContainsString('data-sefar-email-template=', $html);
        $this->assertStringContainsString(route('clientes.status'), $html);
    }

    public function test_transport_timeouts_are_marked_for_review_and_never_automatically_resent(): void
    {
        $user = $this->client();
        $this->record($user, [$this->cosStatus(6)]);
        $notification = CosStatusNotification::sole();
        $pending = \Mockery::mock(\Illuminate\Mail\PendingMail::class);
        $pending->shouldReceive('send')->once()->andThrow(new \RuntimeException('sensitive transport detail'));
        $mailer = Mail::mailer('array');
        Mail::shouldReceive('mailer')->andReturn($mailer);
        Mail::shouldReceive('to')->once()->with($user->email)->andReturn($pending);
        $this->send($notification);
        $this->send($notification);
        $this->assertSame('uncertain', $notification->fresh()->status);
        $this->assertSame('delivery_needs_review', $notification->fresh()->error_code);
    }

    public function test_crash_after_provider_acceptance_is_reconciled_without_sending_twice(): void
    {
        $user = $this->client();
        $this->record($user, [$this->cosStatus(6)]);
        $log = $this->mailLog(['status' => 'accepted', 'accepted_at' => now()]);
        $notification = CosStatusNotification::sole();
        $notification->update(['status' => 'sending', 'app_mail_log_id' => $log->id]);
        Mail::fake();
        $this->send($notification);
        $this->assertSame('sent', $notification->fresh()->status);
        Mail::assertNothingSent();
    }

    public function test_late_delivery_confirmation_reconciles_an_uncertain_notification_without_resending(): void
    {
        $user = $this->client();
        $this->record($user, [$this->cosStatus(6)]);
        $log = $this->mailLog(['status' => 'failed']);
        $notification = CosStatusNotification::sole();
        $notification->update(['status' => 'uncertain', 'app_mail_log_id' => $log->id]);
        Queue::fake();
        $this->artisan('cos:dispatch-status-notifications')->assertExitCode(0);
        Queue::assertNothingPushed();
        // SES can confirm delivery after the transport has timed out.
        $log->update(['status' => 'delivered']);
        $this->artisan('cos:dispatch-status-notifications')->assertExitCode(0);
        Queue::assertPushed(SendCosStatusNotification::class, fn ($job) => $job->notificationId === $notification->id);
        Mail::fake();
        $this->send($notification);
        $this->assertSame('sent', $notification->fresh()->status);
        Mail::assertNothingSent();
    }

    public function test_suppressed_addresses_and_non_clients_never_receive_an_email(): void
    {
        $user = $this->client();
        $this->record($user, [$this->cosStatus(6)]);
        $this->mock(EmailDeliveryPolicy::class)->shouldReceive('blocked')->with($user->email)->andReturnTrue();
        Mail::fake();
        $this->send(CosStatusNotification::sole());
        $this->assertSame('suppressed', CosStatusNotification::sole()->status);
        $internal = User::factory()->create(['arraycos' => [$this->cosStatus()]]);
        $internal->syncRoles([]);
        $this->record($internal, [$this->cosStatus(6)]);
        $this->assertDatabaseCount('cos_status_notifications', 1);
        Mail::assertNothingSent();
    }

    public function test_local_webhook_recalculation_calls_the_local_snapshot_only_and_uses_the_existing_database_queue(): void
    {
        $user = $this->client();
        $snapshot = $this->mock(ClientCosSnapshotService::class);
        $snapshot->shouldReceive('rebuildLocal')->once()->with(\Mockery::on(fn ($u) => $u->is($user)), true, 'monday')->andReturnTrue();
        $job = new RecalculateCosAfterWebhook($user->id, 'monday');
        $this->assertSame('cos', $job->connection);
        $this->assertSame('cos-refresh', $job->queue);
        $job->handle($snapshot);
        Http::assertNothingSent();
    }

    public function test_rollbacks_do_not_store_a_transition_or_enqueue_an_email(): void
    {
        $user = $this->client();
        try {
            DB::transaction(function () use ($user): void {
                $this->record($user, [$this->cosStatus(6)]);
                throw new \RuntimeException('rollback');
            });
        } catch (\RuntimeException) {}
        $this->assertDatabaseCount('cos_status_states', 0);
        $this->assertDatabaseCount('cos_status_notifications', 0);
        Queue::assertNotPushed(SendCosStatusNotification::class);
    }

    public function test_history_is_internal_only_and_exposes_the_status_change_for_review(): void
    {
        $this->get(route('cos-notifications.history'))->assertRedirect();
        $client = $this->client();
        $this->actingAs($client)->get(route('cos-notifications.history'))->assertForbidden();
        Permission::findOrCreate('administrador');
        Role::findOrCreate('Administrador');
        $admin = User::factory()->create();
        $admin->syncRoles(['Administrador']); $admin->givePermissionTo('administrador');
        $this->record($client, [$this->cosStatus(6)]);
        $this->actingAs($admin)->get(route('cos-notifications.history'))->assertOk()
            ->assertSee('Genealogía aprobada')->assertSee('Genealogía en proceso');
        $client->givePermissionTo('administrador');
        $this->actingAs($client)->get(route('cos-notifications.history'))->assertForbidden();
    }
}
