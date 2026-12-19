<?php

namespace Tests\Feature;

use App\Jobs\NotifyCaptureOwner;
use App\Mail\Transports\AppMailTransport;
use App\Models\{AppMailLog, CrmCaptureAsset, CrmCaptureEvent, CrmCaptureOwnerNotification, User};
use App\Services\{CrmCaptureLinks, CrmCaptureOwnerNotifications, CrmCaptureService};
use Illuminate\Mail\{MailManager, Transport\ArrayTransport};
use Illuminate\Support\Facades\{Bus, DB, Http, Mail, Schema, URL};
use Illuminate\Support\Str;
use Spatie\Permission\Models\Role;
use Symfony\Component\Mailer\Exception\TransportException;
use Tests\TestCase;

class CrmCaptureOwnerNotificationsTest extends TestCase
{
    private User $seller;
    private User $client;
    private CrmCaptureAsset $asset;
    private ArrayTransport $transport;

    protected function setUp(): void
    {
        parent::setUp();
        config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:', 'cache.default' => 'array',
            'session.driver' => 'array', 'app.key' => 'base64:'.base64_encode(str_repeat('n', 32)),
            'mail.default' => 'app-mail', 'app_mail.original_mailer' => 'array', 'mail.mailers.array' => ['transport' => 'array'],
            'mail.from.address' => 'app@correo.invalid', 'mail.from.name' => 'Sefar Universal']);
        DB::purge('sqlite');
        $this->artisan('migrate', ['--path' => [
            'database/migrations/2014_10_12_000000_create_users_table.php', 'database/migrations/2021_03_08_173429_create_permission_tables.php',
            'database/migrations/2026_11_23_090000_create_leads_table.php', 'database/migrations/2026_11_27_190000_create_app_mail_logs_table.php',
            'database/migrations/2026_12_18_130000_create_crm_capture_tools.php', 'database/migrations/2026_12_18_140000_create_crm_capture_owner_notifications.php',
        ]])->assertSuccessful();
        Schema::table('users', fn ($table) => $table->unsignedBigInteger('owner_id')->nullable());
        Schema::create('notifications', function ($table) {
            $table->uuid('id')->primary();$table->string('type');$table->morphs('notifiable');$table->text('data');$table->timestamp('read_at')->nullable();$table->timestamps();
        });
        foreach (['Cliente', 'Ventas', 'Administrador'] as $role) Role::findOrCreate($role);
        $this->seller = User::factory()->create(['name' => 'Vendedora asignada', 'email' => 'seller@correo.invalid'])->syncRoles('Ventas');
        $this->client = User::factory()->create(['name' => 'María Pérez', 'email' => 'maria@correo.invalid', 'owner_id' => $this->seller->id])->syncRoles('Cliente');
        $this->asset = CrmCaptureAsset::create(['slug' => (string) Str::uuid(), 'type' => 'form', 'name' => 'Interés en España', 'title' => 'Tu siguiente paso',
            'button' => 'Enviar', 'is_active' => true, 'fields' => [
                ['key' => 'name', 'type' => 'text', 'label' => 'Nombre', 'required' => true], ['key' => 'email', 'type' => 'email', 'label' => 'Correo', 'required' => true],
                ['key' => 'question', 'type' => 'textarea', 'label' => 'Tu consulta', 'required' => true],
            ]]);
        $this->withoutMiddleware(\App\Http\Middleware\AuditRequests::class);
        Http::preventStrayRequests();Bus::fake([NotifyCaptureOwner::class]);
        // Exercise real database notifications and the app's logged mail router, with an in-memory provider only.
        Mail::swap(new MailManager($this->app));
        Mail::extend('app-mail', fn () => new AppMailTransport);
        $this->transport = Mail::mailer('array')->getSymfonyTransport();
    }

    private function submitUrl(): string
    {
        $url = app(CrmCaptureLinks::class)->forEmail($this->client->email)->url($this->asset);
        parse_str(parse_url($url, PHP_URL_QUERY), $query);
        return URL::temporarySignedRoute('crm.capture.submit', now()->addHour(), ['slug' => $this->asset->slug, 'recipient_token' => $query['recipient_token']]);
    }

    private function payload(): array
    {
        return ['request_id' => (string) Str::uuid(), 'answers' => ['name' => 'María corregida', 'email' => 'corrected@correo.invalid', 'question' => 'Mi consulta privada para el vendedor.']];
    }

    private function process(): CrmCaptureOwnerNotification
    {
        $notice = CrmCaptureOwnerNotification::sole();
        (new NotifyCaptureOwner($notice->id))->handle(app(CrmCaptureOwnerNotifications::class));
        return $notice->fresh();
    }

    public function test_submission_notifies_the_assigned_seller_in_app_and_by_branded_email_once_with_a_private_exact_link(): void
    {
        $payload = $this->payload();$url = $this->submitUrl();
        $this->postJson($url, $payload)->assertOk();$this->postJson($url, $payload)->assertOk();
        Bus::assertDispatchedAfterResponseTimes(NotifyCaptureOwner::class, 1);
        $this->assertSame(1, CrmCaptureOwnerNotification::count());$this->assertSame(0, $this->seller->notifications()->count());
        $notice = $this->process();$event = CrmCaptureEvent::sole();
        $this->assertSame('sent', $notice->email_status);$this->assertNotNull($notice->app_notified_at);$this->assertNotNull($notice->email_sent_at);
        $this->assertSame('accepted', $notice->mailLog->status);$this->assertSame(['seller@correo.invalid'], $notice->mailLog->recipients);
        $notification = $this->seller->notifications()->sole();$data = $notification->data;
        $this->assertSame('crm_form_response', $data['category']);$this->assertSame('Revisar respuesta', $data['action_text']);
        $this->assertStringContainsString('María Pérez', $data['body']);$this->assertStringNotContainsString('consulta privada', $data['body']);
        $this->assertStringContainsString('response='.$event->id, $data['action_url']);$this->assertStringEndsWith('#capture-response-'.$event->id, $data['action_url']);
        $message = $this->transport->messages()->sole()->getOriginalMessage();
        $this->assertSame('seller@correo.invalid', $message->getTo()[0]->getAddress());$this->assertSame([], $message->getCc());$this->assertSame([], $message->getBcc());
        $this->assertStringContainsString('data-sefar-email-template=', $message->getHtmlBody());$this->assertStringContainsString('Revisar respuesta en su ficha', $message->getHtmlBody());
        $this->assertStringContainsString(e($data['action_url']), $message->getHtmlBody());$this->assertStringContainsString($data['action_url'], $message->getTextBody());
        $this->assertStringNotContainsString('consulta privada', $message->getHtmlBody());$this->assertSame((string) $notice->id, $message->getHeaders()->get('X-Sefar-Capture-Owner-Notification')->getBodyAsString());
        $this->actingAs($this->seller)->get($data['action_url'])->assertOk()->assertSee('Mi consulta privada para el vendedor.')->assertSee('Ver todo el historial');
        $this->get(route('notifications.index'))->assertOk()->assertSee('Nuevo formulario recibido')->assertSee('Revisar respuesta');
        $this->patch(route('notifications.read',$notification->id))->assertRedirect($data['action_url']);$this->assertNotNull($notification->fresh()->read_at);
        app(CrmCaptureOwnerNotifications::class)->process($notice->id);$this->artisan('capture:notify-owners')->assertSuccessful();
        $this->assertSame(1, $this->seller->notifications()->count());$this->assertCount(1, $this->transport->messages());$this->assertSame(1, AppMailLog::count());
        if ($folder = getenv('SEFAR_CAPTURE_NOTIFICATIONS_DIR')) {
            if (!is_dir($folder)) mkdir($folder, 0777, true);file_put_contents($folder.'/owner-email.html', $message->getHtmlBody());
        }
        Http::assertNothingSent();
    }

    public function test_notification_link_keeps_an_older_response_visible_and_never_opens_another_persons_response(): void
    {
        $this->postJson($this->submitUrl(), $this->payload())->assertOk();$event = CrmCaptureEvent::sole();
        for ($i = 0; $i < 17; $i++) CrmCaptureEvent::create(['asset_id' => $this->asset->id, 'request_id' => (string) Str::uuid(), 'kind' => 'crm.form_submitted',
            'payload_hash' => str_repeat('a', 64), 'client_id' => $this->client->id, 'data' => ['question' => 'Respuesta más reciente '.$i], 'field_snapshot' => []]);
        $other = User::factory()->create(['owner_id' => $this->seller->id])->syncRoles('Cliente');
        $foreign = CrmCaptureEvent::create(['asset_id' => $this->asset->id, 'request_id' => (string) Str::uuid(), 'kind' => 'crm.form_submitted',
            'payload_hash' => str_repeat('b', 64), 'client_id' => $other->id, 'data' => ['question' => 'Dato de otra ficha'], 'field_snapshot' => []]);
        $link = app(CrmCaptureOwnerNotifications::class)->responseUrl($event);
        $this->getJson($link)->assertUnauthorized();
        $page = $this->actingAs($this->seller)->get($link)->assertOk()->assertSee('Mi consulta privada para el vendedor.')->assertDontSee('Respuesta más reciente')->assertDontSee('Dato de otra ficha');
        $this->assertCount(1, $page->viewData('events'));$this->assertSame($event->id, $page->viewData('events')->first()->id);
        $this->get(route('crm.capture.client-responses', ['user' => $this->client, 'response' => $foreign->id]))->assertNotFound();
        $this->actingAs($this->client)->get($link)->assertForbidden();
        $stranger = User::factory()->create()->syncRoles('Ventas');$this->actingAs($stranger)->get($link)->assertForbidden();
        $admin = User::factory()->create()->syncRoles('Administrador');$this->actingAs($admin)->get($link)->assertOk();
        $this->client->update(['owner_id' => $stranger->id]);$this->actingAs($this->seller)->get($link)->assertForbidden();
    }

    public function test_recovery_command_sends_a_committed_pending_notice_without_a_queue_worker(): void
    {
        $this->postJson($this->submitUrl(), $this->payload())->assertOk();
        $this->assertSame('pending', CrmCaptureOwnerNotification::sole()->email_status);$this->assertCount(0, $this->transport->messages());
        $this->artisan('capture:notify-owners')->assertSuccessful();$this->artisan('capture:notify-owners')->assertSuccessful();
        $this->assertSame('sent', CrmCaptureOwnerNotification::sole()->email_status);$this->assertCount(1, $this->transport->messages());
        $this->assertSame(1, $this->seller->notifications()->count());
    }

    public function test_an_email_failure_preserves_the_response_and_app_notice_and_is_not_blindly_resent(): void
    {
        $transport = new class extends ArrayTransport {
            public int $attempts = 0;
            public function send(\Symfony\Component\Mime\RawMessage $message, ?\Symfony\Component\Mailer\Envelope $envelope = null): ?\Symfony\Component\Mailer\SentMessage {
                $this->attempts++;throw new TransportException('Provider acknowledgement timed out.');
            }
        };
        Mail::mailer('array')->setSymfonyTransport($transport);
        $this->postJson($this->submitUrl(), $this->payload())->assertOk();$notice = $this->process();
        $this->assertSame(1, CrmCaptureEvent::count());$this->assertSame(1, $this->seller->notifications()->count());
        $this->assertSame('uncertain', $notice->email_status);$this->assertSame('failed', $notice->mailLog->status);
        app(CrmCaptureOwnerNotifications::class)->process($notice->id);$this->travel(6)->minutes();$this->artisan('capture:notify-owners')->assertSuccessful();$this->travelBack();
        $this->assertSame(1, $transport->attempts);$this->assertSame(1, $this->seller->notifications()->count());
        $notice->mailLog->update(['status' => 'accepted', 'accepted_at' => now()]);
        app(CrmCaptureOwnerNotifications::class)->process($notice->id);$this->assertSame('sent', $notice->fresh()->email_status);$this->assertSame(1, $transport->attempts);
    }

    public function test_missing_or_represented_owners_are_not_replaced_by_the_form_creator(): void
    {
        $this->client->update(['owner_id' => null]);$this->asset->update(['owner_id' => $this->seller->id]);
        app(CrmCaptureService::class)->submit($this->asset, ['request_id' => (string) Str::uuid(), 'answers' => ['name' => 'María', 'email' => $this->client->email, 'question' => 'Consulta']]);
        $otherClient = User::factory()->create()->syncRoles('Cliente');$this->client->update(['owner_id' => $otherClient->id]);
        app(CrmCaptureService::class)->submit($this->asset, ['request_id' => (string) Str::uuid(), 'answers' => ['name' => 'María', 'email' => $this->client->email, 'question' => 'Otra consulta']]);
        $cta = CrmCaptureAsset::create(['slug' => (string) Str::uuid(), 'type' => 'cta', 'name' => 'CTA', 'title' => 'CTA', 'button' => 'Ir', 'is_active' => true, 'target_url' => 'https://sefaruniversal.com/']);
        $this->client->update(['owner_id' => $this->seller->id]);
        app(CrmCaptureService::class)->submit($cta, ['request_id' => (string) Str::uuid()], app(CrmCaptureLinks::class)->forEmail($this->client->email));
        $this->assertSame(0, CrmCaptureOwnerNotification::count());$this->assertSame(0, DB::table('notifications')->count());$this->assertCount(0, $this->transport->messages());
        Bus::assertNotDispatchedAfterResponse(NotifyCaptureOwner::class);
    }

    public function test_a_rolled_back_form_never_creates_or_delivers_a_seller_notice(): void
    {
        try {
            DB::transaction(function () {
                app(CrmCaptureService::class)->submit($this->asset, ['request_id' => (string) Str::uuid(), 'answers' => ['name' => 'María', 'email' => $this->client->email, 'question' => 'Rollback']]);
                throw new \RuntimeException('Rollback fixture');
            });
        } catch (\RuntimeException $e) { $this->assertSame('Rollback fixture', $e->getMessage()); }
        $this->assertSame(0, CrmCaptureEvent::count());$this->assertSame(0, CrmCaptureOwnerNotification::count());
        $this->artisan('capture:notify-owners')->assertSuccessful();$this->assertCount(0, $this->transport->messages());
        Bus::assertNotDispatchedAfterResponse(NotifyCaptureOwner::class);
    }

    public function test_a_reassignment_before_delivery_uses_the_new_assigned_seller_without_notifying_the_previous_one(): void
    {
        $this->postJson($this->submitUrl(), $this->payload())->assertOk();
        $newOwner = User::factory()->create(['email'=>'new-owner@correo.invalid'])->syncRoles('Ventas');$this->client->update(['owner_id' => $newOwner->id]);
        $notice = $this->process();$this->assertSame('sent', $notice->email_status);$this->assertSame($newOwner->id,$notice->owner_id);
        $this->assertSame(0, $this->seller->notifications()->count());$this->assertSame(1,$newOwner->notifications()->count());
        $message=$this->transport->messages()->sole()->getOriginalMessage();$this->assertSame('new-owner@correo.invalid',$message->getTo()[0]->getAddress());
    }
}
