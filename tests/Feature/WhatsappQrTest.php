<?php

namespace Tests\Feature;

use App\Http\Middleware\AuditRequests;
use App\Models\{CommunicationMessage, CommunicationThread, User, WhatsappQrAccount};
use App\Services\{CommunicationService, WhatsappQrGateway, WhatsappQrMessaging};
use Illuminate\Support\Facades\{Cache, DB, Http, Queue, Schema};
use Illuminate\Support\Str;
use Spatie\Permission\Models\{Permission, Role};
use Tests\TestCase;

class WhatsappQrTest extends TestCase
{
    use \Tests\Concerns\RegistrationSchema;
    private User $admin;
    private User $seller;
    private User $client;

    protected function setUp(): void
    {
        parent::setUp();
        config(['database.default'=>'sqlite','database.connections.sqlite.database'=>':memory:','cache.default'=>'array','session.driver'=>'array',
            'app.key'=>'base64:'.base64_encode(str_repeat('q',32)), 'whatsapp_qr.enabled'=>true,
            'whatsapp_qr.gateway_url'=>'http://127.0.0.1:8791','whatsapp_qr.shared_secret'=>str_repeat('s',40)]);
        DB::purge('sqlite'); Cache::flush(); Http::preventStrayRequests(); Queue::fake();
        $this->withoutMiddleware(AuditRequests::class);
        $this->createRegistrationSchema();
        Schema::table('users',fn ($table)=>$table->unsignedBigInteger('owner_id')->nullable());
        $this->artisan('migrate',['--path'=>[
            'database/migrations/2026_05_07_100000_create_settings_table.php',
            'database/migrations/2026_11_23_090000_create_leads_table.php',
            'database/migrations/2026_11_23_110000_create_crm_activities_and_quotes.php',
            'database/migrations/2026_11_27_190000_create_app_mail_logs_table.php',
            'database/migrations/2026_11_27_200000_add_email_suppressions_and_followup_limits.php',
            'database/migrations/2026_12_01_120000_extend_crm_quotes_with_templates_delivery_and_payment.php',
            'database/migrations/2026_12_02_130000_add_soft_deletes_to_crm_quotes.php',
            'database/migrations/2026_11_04_120000_create_brightbean_integration_tables.php',
            'database/migrations/2026_11_05_170000_create_brightbean_outbound_messages_table.php',
            'database/migrations/2026_12_04_140000_create_communications_and_quote_automations.php',
            'database/migrations/2026_12_10_190000_add_external_source_to_communication_threads.php',
            'database/migrations/2026_12_11_010000_create_whatsapp_qr_accounts.php',
        ]])->assertExitCode(0);
        foreach (['Administrador','Ventas'] as $role) Role::findOrCreate($role);
        foreach (['administrador','crud.users.index'] as $permission) Permission::findOrCreate($permission);
        Role::findByName('Administrador')->givePermissionTo(['administrador','crud.users.index']);
        Role::findByName('Ventas')->givePermissionTo('crud.users.index');
        app(\Spatie\Permission\PermissionRegistrar::class)->forgetCachedPermissions();
        $this->admin=User::factory()->create()->syncRoles('Administrador');
        $this->seller=User::factory()->create()->syncRoles('Ventas');
        $this->client=User::factory()->create(['owner_id'=>$this->seller->id,'contrato'=>true])->syncRoles('Cliente');
    }

    private function account(): WhatsappQrAccount
    {
        return WhatsappQrAccount::create(['uuid'=>(string)Str::uuid(),'label'=>'Atención QR','created_by'=>$this->admin->id,'enabled'=>true]);
    }

    private function event(int $cursor=1): array
    {
        return ['cursor'=>$cursor,'event_id'=>'event-'.$cursor,'remote_jid'=>'584121234567@s.whatsapp.net','phone'=>'584121234567',
            'body'=>'Quisiera revisar mi propuesta.','occurred_at'=>now()->subMinute()->toIso8601String(),'direction'=>'in','external_message_id'=>'wa-'.$cursor];
    }

    public function test_creating_a_number_does_not_open_a_session_and_only_internal_admins_see_the_qr_screen(): void
    {
        config(['whatsapp_qr.enabled'=>false]);
        $this->actingAs($this->admin)->get(route('communications.whatsapp-qr'))->assertOk()->assertSee('todavía no está habilitada');
        $this->post(route('communications.whatsapp-qr.store'),['label'=>'Atención teléfono'])->assertRedirect();
        $account=WhatsappQrAccount::sole(); $this->assertFalse($account->enabled);
        $this->assertSame('disconnected',$account->status);
        $this->actingAs($this->seller)->get(route('communications.whatsapp-qr'))->assertForbidden();
        $this->client->assignRole('Administrador');
        $this->actingAs($this->client)->get(route('communications.whatsapp-qr.state',$account))->assertForbidden();
        Http::assertNothingSent();
    }

    public function test_gateway_requests_are_signed_and_qr_is_ephemeral_private_admin_only(): void
    {
        $account=$this->account();
        Http::fake(function ($request) {
            $path=parse_url($request->url(),PHP_URL_PATH);
            $timestamp=$request->header('X-Sefar-Timestamp')[0]; $nonce=$request->header('X-Sefar-Nonce')[0];
            $expected=hash_hmac('sha256',$request->method()."\n".$path."\n".$timestamp."\n".$nonce."\n".$request->body(),str_repeat('s',40));
            $this->assertSame($expected,$request->header('X-Sefar-Signature')[0]);
            $this->assertTrue(Str::isUuid($nonce));
            return Http::response(['status'=>'qr','qr_data_url'=>'data:image/png;base64,aGVsbG8=','phone'=>null]);
        });
        $page=$this->actingAs($this->admin)->get(route('communications.whatsapp-qr.state',$account))->assertOk()
            ->assertJsonPath('status','qr')->assertJsonPath('qr_data_url','data:image/png;base64,aGVsbG8=');
        $this->assertStringContainsString('no-store',$page->headers->get('Cache-Control'));
        $this->assertStringNotContainsString('base64',json_encode(DB::table('whatsapp_qr_accounts')->first()));
        $this->actingAs($this->seller)->get(route('communications.whatsapp-qr.state',$account))->assertForbidden();
        Http::assertSentCount(1);
    }

    public function test_two_numbers_keep_distinct_threads_encrypted_messages_and_transactional_cursors(): void
    {
        $one=$this->account(); $two=$this->account(); $event=$this->event();
        $batch=['events'=>[$event],'next_cursor'=>1];
        Http::fake(function () use (&$batch) { return Http::response($batch); });
        $sync=app(WhatsappQrMessaging::class);
        $this->assertSame(1,$sync->sync($one)); $this->assertSame(1,$sync->sync($two));
        $this->assertSame(2,CommunicationThread::count()); $this->assertSame(2,CommunicationMessage::count());
        $this->assertSame(1,$one->fresh()->event_cursor);
        $this->assertNull(CommunicationThread::first()->client_id);
        $raw=DB::table('communication_messages')->first();
        $this->assertStringNotContainsString('Quisiera',$raw->body); $this->assertStringNotContainsString('584121234567',$raw->headers);
        $batch=['events'=>[],'next_cursor'=>1];
        $this->assertSame(0,$sync->sync($one->fresh()));
        $batch=['events'=>[$event],'next_cursor'=>2];
        try { $sync->sync($one->fresh()); $this->fail('A stale event must not advance the cursor.'); }
        catch (\RuntimeException $exception) { $this->assertSame(1,$one->fresh()->event_cursor); }
        $this->assertSame(0,DB::table('crm_quote_automation_tasks')->count()); Queue::assertNothingPushed();
    }

    public function test_replies_use_the_incoming_peer_and_account_and_repeated_processing_does_not_resend(): void
    {
        $account=$this->account(); $event=$this->event();
        Http::fake(function ($request) use (&$event,$account) {
            if ($request->method()==='GET') return Http::response(['events'=>[$event],'next_cursor'=>$event['cursor']]);
            $this->assertStringContainsString('/'.$account->uuid.'/messages',$request->url());
            $this->assertSame($event['remote_jid'],$request['remote_jid']);
            $this->assertTrue(Str::isUuid($request['request_id']));
            return Http::response(['id'=>'sent-qr-1','status'=>'sent']);
        });
        app(WhatsappQrMessaging::class)->sync($account);
        $thread=CommunicationThread::sole(); $thread->update(['client_id'=>$this->client->id]);
        $service=app(CommunicationService::class);
        $message=$service->enqueue($thread,['created_by'=>$this->seller->id,'body'=>'Le ayudamos con su consulta.'],'qr-test-outgoing');
        $this->assertSame('sent',$service->send($message));
        $this->assertSame('sent',$service->send($message->fresh()));
        $this->assertSame('sent-qr-1',$message->fresh()->provider_message_id);
        Http::assertSentCount(2);
        $event['cursor']=2; $event['event_id']='echo'; $event['direction']='out'; $event['external_message_id']='sent-qr-1'; $event['body']=$message->body;
        $this->assertSame(0,app(WhatsappQrMessaging::class)->sync($account->fresh()));
        $this->assertSame(2,CommunicationMessage::count());
    }

    public function test_pause_disables_local_sending_even_if_the_gateway_cannot_confirm_it(): void
    {
        $account=$this->account(); Http::fake(fn ()=>Http::response([],503));
        $this->actingAs($this->admin)->post(route('communications.whatsapp-qr.action',$account),['action'=>'pause'])->assertSessionHasErrors('connection');
        $this->assertFalse($account->fresh()->enabled); $this->assertSame('pause_pending',$account->fresh()->status);
        $before=Http::recorded()->count();
        $this->artisan('whatsapp-qr:sync',['--write'=>true])->assertExitCode(0);
        $this->assertSame($before,Http::recorded()->count());
    }

    public function test_pairing_a_different_phone_preserves_the_original_identity_and_disables_the_slot(): void
    {
        $account=$this->account(); $account->update(['phone'=>'584121111111']);
        Http::fake(fn ($request)=>Http::response(['status'=>$request->method()==='GET'?'connected':'disconnected','phone'=>'584122222222']));
        $this->actingAs($this->admin)->get(route('communications.whatsapp-qr.state',$account))->assertOk()
            ->assertJsonPath('status','identity_mismatch')->assertJsonPath('qr_data_url',null);
        $this->assertFalse($account->fresh()->enabled);
        $this->assertSame('584121111111',$account->fresh()->phone);
        Http::assertSent(fn ($request)=>$request->method()==='POST' && str_ends_with($request->url(),'/pause'));
    }

    public function test_early_and_late_outgoing_events_reconcile_a_lost_http_confirmation_without_duplicate_history(): void
    {
        $account=$this->account(); $event=$this->event(); $mode='early'; $cursor=1;
        Http::fake(function ($request) use ($account,&$event,&$mode,&$cursor) {
            if ($request->method()==='GET') {
                parse_str(parse_url($request->url(),PHP_URL_QUERY),$query);
                $after=(int)($query['after']??0);
                return Http::response(['events'=>$event['cursor']>$after?[$event]:[],'next_cursor'=>max($after,$event['cursor'])]);
            }
            $event=['cursor'=>++$cursor,'event_id'=>'echo-'.$mode,'remote_jid'=>'584121234567@s.whatsapp.net','phone'=>'584121234567',
                'body'=>$request['text'],'occurred_at'=>now()->toIso8601String(),'direction'=>'out','external_message_id'=>'ack-'.$mode,'request_id'=>$request['request_id']];
            if ($mode==='early') app(WhatsappQrMessaging::class)->sync($account->fresh());
            return Http::response([],503);
        });
        app(WhatsappQrMessaging::class)->sync($account);
        $thread=CommunicationThread::sole(); $thread->update(['client_id'=>$this->client->id]);
        $service=app(CommunicationService::class);
        foreach (['early','late'] as $currentMode) {
            $mode=$currentMode;
            $message=$service->enqueue($thread,['created_by'=>$this->seller->id,'body'=>'Respuesta '.$mode],'qr-confirmation-'.$mode);
            $this->assertSame($mode==='early'?'sent':'uncertain',$service->send($message));
            if ($mode==='late') {
                $this->assertSame('uncertain',$service->send($message->fresh()));
                $this->assertSame(0,app(WhatsappQrMessaging::class)->sync($account->fresh()));
            }
            $this->assertSame('sent',$message->fresh()->status);
            $this->assertSame('ack-'.$mode,$message->fresh()->provider_message_id);
        }
        $this->assertSame(3,CommunicationMessage::count());
        $this->assertCount(2,Http::recorded(fn ($request)=>$request->method()==='POST'));
    }

    public function test_default_preview_never_contacts_the_gateway_and_http_is_restricted_to_loopback(): void
    {
        $account=$this->account();
        $this->artisan('whatsapp-qr:sync')->assertExitCode(0); Http::assertNothingSent();
        config(['whatsapp_qr.gateway_url'=>'http://example.test']);
        $this->expectException(\RuntimeException::class);
        app(WhatsappQrGateway::class)->request($account,'POST','/start');
    }
}
