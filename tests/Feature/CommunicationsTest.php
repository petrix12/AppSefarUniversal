<?php
namespace Tests\Feature;

use App\Http\Middleware\{AuditRequests,AuditIntegrationTokenRequests};
use App\Models\{User,Lead,Servicio,CrmQuote,CrmQuoteDelivery,CrmQuoteAutomationTask,CommunicationThread,CommunicationMessage,CommunicationMailAccount,BrightbeanMessage,BrightbeanOutboundMessage};
use App\Services\{CommunicationService,CommunicationInboundEmail,CrmQuoteDeliveryService,CrmQuoteAutomationService,CrmQuoteTemplates,CrmQuotePdf,AppMailSesFactory,SellerMailAccountService};
use Carbon\Carbon;
use Illuminate\Support\Facades\{DB,Schema,Http,Queue};
use Illuminate\Support\Str;
use Illuminate\Mail\MailManager;
use Spatie\Permission\Models\{Role,Permission};
use Tests\TestCase;

class CommunicationsTest extends TestCase
{
    use \Tests\Concerns\RegistrationSchema;
    private User $admin;
    private User $seller;
    private User $person;
    private Servicio $service;

    protected function setUp(): void
    {
        parent::setUp();
        config(['database.default'=>'sqlite','database.connections.sqlite.database'=>':memory:','cache.default'=>'array','session.driver'=>'array',
            'app.key'=>'base64:'.base64_encode(str_repeat('m',32)),'mail.default'=>'app-mail','app_mail.original_mailer'=>'array',
            'mail.from.address'=>'app@example.test','mail.from.name'=>'Sefar Universal','services.openrouter.key'=>'fake-ai-key',
            'communications.reply_to'=>'app@sefaruniversal.eu',
            'app_mail.ses'=>['key'=>'fake','secret'=>'fake','region'=>'us-east-1','from_email'=>'novedades@example.test','from_name'=>'Sefar Universal']]);
        DB::purge('sqlite'); \Illuminate\Support\Facades\Cache::flush(); Carbon::setTestNow(Carbon::parse('2026-12-04T18:00:00Z'));
        Http::preventStrayRequests(); Queue::fake(); $this->withoutMiddleware([AuditRequests::class,AuditIntegrationTokenRequests::class]);
        $this->createRegistrationSchema();
        Schema::table('users',fn ($t)=>$t->unsignedBigInteger('owner_id')->nullable());
        Schema::table('servicios',fn ($t)=>$t->text('descripcion_publica')->nullable());
        $this->service=Servicio::create(['nombre'=>'Recurso de Alzada','id_hubspot'=>'alzada','precio'=>2205]);
        $userColumns=Schema::getColumnListing('users');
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
            'database/migrations/2026_12_11_100000_add_google_oauth_to_communication_mail_accounts.php',
            'database/migrations/2026_12_18_120000_extend_communication_workflow.php',
        ]])->assertExitCode(0);
        $this->assertSame($userColumns,Schema::getColumnListing('users'));
        foreach (['Administrador','Ventas'] as $role) Role::findOrCreate($role);
        foreach (['administrador','crud.users.index'] as $permission) Permission::findOrCreate($permission);
        Role::findByName('Administrador')->givePermissionTo(['administrador','crud.users.index']);
        Role::findByName('Ventas')->givePermissionTo('crud.users.index');
        app(\Spatie\Permission\PermissionRegistrar::class)->forgetCachedPermissions();
        $this->admin=User::factory()->create(['email'=>'admin@example.test'])->syncRoles('Administrador');
        $this->seller=User::factory()->create(['email'=>'seller@example.test'])->syncRoles('Ventas');
        $this->person=User::factory()->create(['email'=>'represented@example.test','owner_id'=>$this->seller->id,'contrato'=>true])->syncRoles('Cliente');
        $this->mock(AppMailSesFactory::class)->shouldReceive('make')->andReturnUsing(fn ()=>app(MailManager::class)->mailer('array')->getSymfonyTransport());
        $this->partialMock(SellerMailAccountService::class)->shouldReceive('transport')->andReturnUsing(fn ()=>app(MailManager::class)->mailer('array')->getSymfonyTransport());
        $this->mock(CrmQuotePdf::class)->shouldReceive('render')->andReturn('%PDF fixture');
    }
    protected function tearDown(): void { Carbon::setTestNow(); parent::tearDown(); }
    private function account(?User $user=null): CommunicationMailAccount
    {
        $user??=$this->seller;
        $account=CommunicationMailAccount::create(['user_id'=>$user->id,'email'=>$user->email,'display_name'=>$user->name,'smtp_host'=>'smtp.example.test',
            'smtp_port'=>587,'encryption'=>'tls','username'=>$user->email,'password'=>'private-mail-password']);
        $account->update(['tested_at'=>now(),'tested_fingerprint'=>$account->fingerprint()]); return $account;
    }
    private function quote(?User $user=null): CrmQuote
    {
        $quote=CrmQuote::create(['quote_number'=>'COT-2026-'.str_pad((string)(CrmQuote::count()+1),6,'0',STR_PAD_LEFT),'client_id'=>($user??$this->person)->id,
            'servicio_id'=>$this->service->id,'title'=>'Estrategia jurídica','currency'=>'EUR','subtotal'=>2205,'tax_amount'=>0,'total'=>2205,'status'=>'draft']);
        app(CrmQuoteTemplates::class)->profile($quote); return $quote->fresh();
    }
    private function sent(?CrmQuote $quote=null): CrmQuoteDelivery
    {
        $quote??=$this->quote(); $this->assertTrue(app(CrmQuoteDeliveryService::class)->send($quote)); return $quote->deliveries()->firstOrFail();
    }
    private function inbox(CrmQuoteDelivery $delivery,string $body='Sí, quiero avanzar.',string $id='incoming-1@example.test',array $extra=[]): CommunicationMessage
    {
        return app(CommunicationInboundEmail::class)->record($extra+['message_id'=>$id,'from'=>$delivery->recipient_email,
            'subject'=>'Re: '.$delivery->snapshot['number'],'body'=>$body,'in_reply_to'=>'<'.$delivery->mailLog->provider_message_id.'>']);
    }
    private function ai(string $classification='positive',string $body='Gracias por su interés. Nuestro equipo le acompañará con su propuesta.'): void
    {
        Http::fake(['openrouter.ai/*'=>Http::response(['choices'=>[['message'=>['content'=>json_encode(['classification'=>$classification,'confidence'=>99,'body'=>$body])]]]])]);
    }
    private function messages() { return app(MailManager::class)->mailer('array')->getSymfonyTransport()->messages(); }

    private function followupSchema(array $interested=['budget@example.test','crisantoantonio@gmail.com','crisantoantonio@sefarvzla.com']): void
    {
        config(['communications.followup_interested'=>$interested]);
        $this->artisan('migrate',['--path'=>[
            'database/migrations/2026_03_23_220808_create_tasks_table.php','database/migrations/2026_04_15_082120_make_contact_id_nullable_in_tasks_table.php',
            'database/migrations/2026_05_25_081000_add_task_pool_policy_to_tasks_table.php','database/migrations/2026_05_25_170000_create_notifications_table.php',
            'database/migrations/2026_12_18_130000_create_crm_capture_tools.php','database/migrations/2026_12_18_150000_create_crm_followups.php',
        ]])->assertSuccessful();
        \Illuminate\Support\Facades\Bus::fake([\App\Jobs\ProcessCrmFollowup::class,\App\Jobs\ProcessCommunicationAutomation::class,\App\Jobs\ProcessCrmQuoteAutomation::class]);
    }

    public function test_incoming_followup_creates_one_owner_task_and_alerts_info_and_both_crisanto_addresses_without_duplicates(): void
    {
        $this->followupSchema();$budget=User::factory()->create(['email'=>'budget@example.test'])->syncRoles('Ventas');
        $incoming=app(CommunicationInboundEmail::class)->record(['from'=>$this->person->email,'message_id'=>'followup-1@example.test','subject'=>'Necesito orientación','body'=>'Quiero revisar mi siguiente paso.']);
        app(CommunicationInboundEmail::class)->record(['from'=>$this->person->email,'message_id'=>'followup-1@example.test','body'=>'Reintento']);
        $followup=\App\Models\CrmFollowup::sole();$this->assertSame(0,CommunicationMessage::where('kind','inbound_copy')->count());
        \Illuminate\Support\Facades\Bus::assertDispatchedAfterResponseTimes(\App\Jobs\ProcessCrmFollowup::class,1);
        $service=app(\App\Services\CrmFollowupService::class);$service->process($followup->id);$service->process($followup->id);
        $task=\App\Models\Task::sole();$this->assertSame($this->seller->id,$task->user_id);$this->assertSame($this->person->id,$task->contact_id);$this->assertTrue($task->skip_hubspot_reassignment);
        $this->assertSame($task->id,$followup->fresh()->task_id);$this->assertSame(1,$this->seller->notifications()->count());$this->assertSame(1,$budget->notifications()->count());
        $emails=$this->messages()->map(fn($sent)=>$sent->getOriginalMessage()->getTo()[0]->getAddress())->all();
        $this->assertEqualsCanonicalizing(['seller@example.test','info@sefaruniversal.com','budget@example.test','crisantoantonio@gmail.com','crisantoantonio@sefarvzla.com'],$emails);
        $this->assertCount(5,array_unique($emails));$this->assertSame(5,$followup->recipients()->where('email_status','sent')->count());
        foreach ($this->messages() as $sent) { $mail=$sent->getOriginalMessage();$this->assertStringContainsString('sefar-email-card',$mail->getHtmlBody());$this->assertStringContainsString($service->url($followup),$mail->getTextBody());$this->assertSame([],$mail->getCc()); }
        $ownerMail=$this->messages()->first(fn($sent)=>$sent->getOriginalMessage()->getTo()[0]->getAddress()===$this->seller->email)->getOriginalMessage();
        $this->assertStringContainsString('Quiero revisar mi siguiente paso.',$ownerMail->getTextBody());
        $this->assertSame(1,$followup->recipients()->where('user_id',$budget->id)->count());Http::assertNothingSent();
    }

    public function test_followup_shows_internal_read_and_provider_status_to_authorized_interested_accounts_only(): void
    {
        $this->followupSchema();$budget=User::factory()->create(['email'=>'budget@example.test'])->syncRoles('Ventas');
        $incoming=app(CommunicationInboundEmail::class)->record(['from'=>$this->person->email,'message_id'=>'followup-view@example.test','body'=>'Una consulta que necesita seguimiento.']);
        $followup=\App\Models\CrmFollowup::sole();$service=app(\App\Services\CrmFollowupService::class);$service->process($followup->id);
        $notice=$budget->notifications()->sole();$link=$notice->data['action_url'];
        $this->getJson($link)->assertUnauthorized();$this->actingAs($budget)->get($link)->assertOk()->assertSee('Una consulta que necesita seguimiento.')->assertSee('Aviso registrado')->assertSee('Aceptado por el proveedor')->assertSee('Sin cuenta interna identificada');
        $this->patch(route('notifications.read',$notice->id))->assertRedirect($link);
        $recipient=$followup->recipients()->where('user_id',$budget->id)->sole();$recipient->mailLog->update(['status'=>'delivered','delivered_at'=>now()]);
        $this->get($link)->assertOk()->assertSee('Leída en la app')->assertSee('Entregado al servidor de destino');
        $this->get(route('communications.index',['thread'=>$incoming->thread_id]))->assertNotFound();
        $this->actingAs($this->person)->get($link)->assertForbidden();$stranger=User::factory()->create()->syncRoles('Ventas');$this->actingAs($stranger)->get($link)->assertForbidden();
        $this->actingAs($this->seller)->get($link)->assertOk();$this->actingAs($this->admin)->get($link)->assertOk();
        if ($folder=getenv('SEFAR_FOLLOWUP_DIR')) {
            if (!is_dir($folder)) mkdir($folder,0777,true);$local=fn($html)=>preg_replace_callback('~https?://[^/"\s]+/((?:css|js|vendor|img|fonts)/[^"\s<>]*)~',fn($m)=>'file:///'.str_replace('\\','/',public_path()).'/'.$m[1],$html);
            file_put_contents($folder.'/followup.html',$local($this->get($link)->getContent()));file_put_contents($folder.'/settings.html',$local($this->get(route('communications.settings'))->getContent()));
        }
    }

    public function test_followup_policy_accepts_both_crisanto_mailboxes_and_deduplicates_only_exact_addresses(): void
    {
        $this->followupSchema();$this->actingAs($this->admin)->put(route('communications.followups.settings'),[
            'events'=>['email','form'],'interested_emails'=>"Crisanto Bello <crisantoantonio@gmail.com>,\nCrisanto <crisantoantonio@sefarvzla.com>\ncrisantoantonio@sefarvzla.com",'email_interested'=>1,'due_days'=>2,
        ])->assertSessionHasNoErrors();
        $policy=app(\App\Services\CrmFollowupPolicy::class)->get();$this->assertSame(['crisantoantonio@gmail.com','crisantoantonio@sefarvzla.com'],$policy['interested_emails']);
        $this->postJson(route('communications.send'),['request_id'=>(string)Str::uuid()])->assertUnprocessable();
        $this->actingAs($this->seller)->put(route('communications.followups.settings'),['events'=>[],'email_interested'=>0,'due_days'=>0])->assertForbidden();
        $this->actingAs($this->admin)->put(route('communications.followups.settings'),['events'=>['email'],'interested_emails'=>'correo-mal','email_interested'=>1,'due_days'=>0])->assertSessionHasErrors('interested_emails');
    }

    public function test_completed_form_and_initial_quote_use_the_same_followup_task_and_interest_notifications(): void
    {
        $this->person->update(['email' => 'persona@correo.invalid']);
        $this->followupSchema([]);
        $asset=\App\Models\CrmCaptureAsset::create(['slug'=>(string)Str::uuid(),'type'=>'form','name'=>'Solicitud de orientación','title'=>'Formulario','button'=>'Enviar','is_active'=>true,
            'fields'=>[['key'=>'email','type'=>'email','label'=>'Correo','required'=>true]]]);
        $event=app(\App\Services\CrmCaptureService::class)->submit($asset,['request_id'=>(string)Str::uuid(),'answers'=>['email'=>$this->person->email]]);
        $service=app(\App\Services\CrmFollowupService::class);$form=\App\Models\CrmFollowup::sole();$service->process($form->id);$service->process($form->id);
        $this->assertSame('form',$form->source_type);$this->assertSame($event->id,$form->source_id);$this->assertSame(1,\App\Models\Task::count());
        $delivery=$this->sent();$quoteFollowup=\App\Models\CrmFollowup::where('source_type','quote')->sole();$service->process($quoteFollowup->id);
        app(CrmQuoteAutomationService::class)->sent($delivery);$service->process($quoteFollowup->id);
        $this->assertSame(2,\App\Models\Task::count());$this->assertSame(2,\App\Models\CrmFollowup::count());$this->assertSame(0,CrmQuoteAutomationTask::where('kind','seller_notice')->count());
        $this->assertSame(2,$this->seller->notifications()->count());$this->assertSame(5,$this->messages()->count());
    }

    public function test_a_followup_without_an_owner_still_informs_info_and_never_notifies_a_represented_account(): void
    {
        $this->followupSchema([$this->person->email]);$this->person->update(['owner_id'=>null]);
        app(CommunicationInboundEmail::class)->record(['from'=>$this->person->email,'message_id'=>'followup-no-owner@example.test','body'=>'Necesito ayuda.']);
        $followup=\App\Models\CrmFollowup::sole();app(\App\Services\CrmFollowupService::class)->process($followup->id);
        $this->assertSame('owner_unassigned',$followup->fresh()->error_code);$this->assertSame(0,\App\Models\Task::count());
        $mail=$this->messages()->sole()->getOriginalMessage();$this->assertSame('info@sefaruniversal.com',$mail->getTo()[0]->getAddress());$this->assertSame(0,$this->person->notifications()->count());
    }

    public function test_email_followup_does_not_resend_uncertain_deliveries_and_keeps_the_task_and_internal_notice(): void
    {
        $this->followupSchema([]);$transport=new class extends \Illuminate\Mail\Transport\ArrayTransport {
            public int $attempts=0;
            public function send(\Symfony\Component\Mime\RawMessage $message,?\Symfony\Component\Mailer\Envelope $envelope=null): ?\Symfony\Component\Mailer\SentMessage {
                $this->attempts++;throw new \Symfony\Component\Mailer\Exception\TransportException('Provider response timeout');
            }
        };
        app(MailManager::class)->mailer('array')->setSymfonyTransport($transport);
        app(CommunicationInboundEmail::class)->record(['from'=>$this->person->email,'message_id'=>'followup-timeout@example.test','body'=>'Mi seguimiento.']);
        $row=\App\Models\CrmFollowup::sole();$service=app(\App\Services\CrmFollowupService::class);$service->process($row->id);$service->process($row->id);
        $this->assertSame(2,$transport->attempts);$this->assertSame(2,$row->recipients()->where('email_status','uncertain')->count());
        $this->assertSame(1,\App\Models\Task::count());$this->assertSame(1,$this->seller->notifications()->count());
        $this->travel(6)->minutes();$this->artisan('communications:followups')->assertSuccessful();$this->travelBack();$this->assertSame(2,$transport->attempts);
        // A full batch of old timeouts must not prevent the next new notice from being processed.
        app(MailManager::class)->mailer('array')->setSymfonyTransport(new \Illuminate\Mail\Transport\ArrayTransport());
        app(CommunicationInboundEmail::class)->record(['from'=>$this->person->email,'message_id'=>'followup-after-timeout@example.test','body'=>'Nueva consulta.']);
        $next=\App\Models\CrmFollowup::latest('id')->firstOrFail();$this->artisan('communications:followups',['--limit'=>1])->assertSuccessful();
        $this->assertSame(2,\App\Models\Task::count());$this->assertSame(2,$next->recipients()->where('email_status','sent')->count());$this->assertSame(2,$transport->attempts);
        $recipient=$row->recipients()->firstOrFail();$recipient->mailLog->update(['status'=>'delivered','delivered_at'=>now()]);
        $this->artisan('communications:followups',['--limit'=>1])->assertSuccessful();$this->assertSame('sent',$recipient->fresh()->email_status);
        $this->assertCount(2,$this->messages());
    }

    public function test_automatic_replies_can_use_app_mailbox_instead_of_the_connected_seller_account(): void
    {
        $this->sharedMailbox();$this->account();$this->actingAs($this->admin)->put(route('communications.prompts'),[
            'reply_prompt'=>'Responde las consultas con claridad.','auto_reply_enabled'=>1,'auto_reply_sender'=>'app',
        ])->assertSessionHasNoErrors();
        $this->ai('help');$incoming=app(CommunicationInboundEmail::class)->record(['from'=>$this->person->email,'message_id'=>'auto-app@example.test','body'=>'¿Cómo puedo avanzar?']);
        $task=DB::table('communication_automation_tasks')->where('message_id',$incoming->id)->first();app(\App\Services\CommunicationAutomation::class)->process($task->id);
        $reply=CommunicationMessage::where('kind','ai_reply')->sole();$this->assertSame('sent',$reply->status);$this->assertSame('app@sefaruniversal.eu',$reply->sender_email);$this->assertNull($reply->sender_account_id);
        $this->assertSame('app_smtp',$reply->mailLog->provider);$this->assertSame('app@sefaruniversal.eu',$this->messages()->last()->getOriginalMessage()->getReplyTo()[0]->getAddress());
        $this->assertNotNull($incoming->fresh()->responded_at);
    }

    public function test_shared_autoreply_requires_a_verified_mailbox_and_is_blocked_if_paused_before_delivery(): void
    {
        $this->sharedMailbox(false);$this->actingAs($this->admin)->put(route('communications.prompts'),[
            'reply_prompt'=>'Instrucciones generales.','auto_reply_enabled'=>1,'auto_reply_sender'=>'app',
        ])->assertSessionHasErrors('auto_reply_sender');
        $this->sharedMailbox();\App\Models\Setting::set('communications.auto_reply_sender','app');
        $thread=app(CommunicationService::class)->emailThread($this->person);
        $reply=app(CommunicationService::class)->enqueue($thread,['kind'=>'ai_reply','subject'=>'Su consulta','body'=>'Respuesta preparada'],'shared-auto-paused');
        \App\Models\Setting::set('communications.shared_enabled','0');$this->assertSame('failed',app(CommunicationService::class)->send($reply));$this->assertCount(0,$this->messages());
    }

    public function test_followups_are_committed_before_processing_and_a_new_owner_is_used_for_pending_work(): void
    {
        $this->followupSchema([]);$service=app(\App\Services\CrmFollowupService::class);
        try {
            DB::transaction(function () {
                $thread=app(CommunicationService::class)->emailThread($this->person);
                $message=$thread->messages()->create(['source_key'=>hash('sha256','rolled-followup'),'direction'=>'in','status'=>'received','kind'=>'manual','body'=>'Mensaje de prueba','recipients'=>[]]);
                app(\App\Services\CrmFollowupService::class)->email($message);throw new \RuntimeException('rollback-followup');
            });
        } catch (\RuntimeException $e) { $this->assertSame('rollback-followup',$e->getMessage()); }
        $this->assertSame(0,\App\Models\CrmFollowup::count());$this->assertSame(0,\App\Models\Task::count());
        app(CommunicationInboundEmail::class)->record(['from'=>$this->person->email,'message_id'=>'followup-new-owner@example.test','body'=>'Atender mi consulta.']);
        $followup=\App\Models\CrmFollowup::sole();$newOwner=User::factory()->create(['email'=>'new-advisor@example.test'])->syncRoles('Ventas');$this->person->update(['owner_id'=>$newOwner->id]);
        $this->artisan('communications:followups')->assertSuccessful();
        $this->assertSame($newOwner->id,\App\Models\Task::sole()->user_id);$this->assertSame(0,$this->seller->notifications()->count());$this->assertSame(1,$newOwner->notifications()->count());
        $emails=$this->messages()->map(fn($sent)=>$sent->getOriginalMessage()->getTo()[0]->getAddress())->all();$this->assertEqualsCanonicalizing(['info@sefaruniversal.com','new-advisor@example.test'],$emails);
    }

    public function test_followup_list_is_scoped_and_disabling_email_for_interested_accounts_keeps_internal_notices(): void
    {
        $this->followupSchema(['budget@example.test']);$budget=User::factory()->create(['email'=>'budget@example.test'])->syncRoles('Ventas');
        $this->actingAs($this->admin)->put(route('communications.followups.settings'),[
            'events'=>['email'],'interested_emails'=>$budget->email,'email_interested'=>0,'due_days'=>2,
        ])->assertSessionHasNoErrors();
        $incoming=app(CommunicationInboundEmail::class)->record(['from'=>$this->person->email,'message_id'=>'followup-internal-only@example.test','body'=>'Mi solicitud de información.']);
        $row=\App\Models\CrmFollowup::sole();app(\App\Services\CrmFollowupService::class)->process($row->id);
        $this->assertSame('2026-12-06',\App\Models\Task::sole()->due_date->format('Y-m-d'));
        $this->assertSame(1,$budget->notifications()->count());$this->assertSame(1,$row->recipients()->where('email_status','disabled')->count());$this->assertCount(2,$this->messages());
        $this->actingAs($this->seller)->get(route('communications.index',['thread'=>$incoming->thread_id]))->assertOk()->assertSee('Ver avisos internos y tarea');
        $this->actingAs($budget)->get(route('communications.followups.index'))->assertOk()->assertSee('Correo recibido');
        $other=User::factory()->create()->syncRoles('Ventas');$this->actingAs($other)->get(route('communications.followups.show',$row))->assertForbidden();
        $this->artisan('migrate',['--path'=>'database/migrations/2026_10_20_120000_add_client_block_fields_to_users_table.php'])->assertSuccessful();
        DB::table('user_access_blocks')->insert(['user_id'=>$this->person->id,'reason'=>'manual','blocked_at'=>now()]);
        $this->actingAs($budget)->get(route('communications.followups.index'))->assertOk()->assertViewHas('followups',fn($rows)=>$rows->isEmpty());
        $this->get(route('communications.followups.show',$row))->assertForbidden();
        $this->actingAs($this->admin)->get(route('communications.followups.index'))->assertOk()->assertSee($this->person->name);
    }

    public function test_rebinding_a_conversation_cancels_followup_delivery_to_the_previous_contact_owner(): void
    {
        $this->followupSchema([]);$incoming=app(CommunicationInboundEmail::class)->record(['from'=>$this->person->email,'message_id'=>'followup-rebound@example.test','body'=>'No divulgar al otro contacto.']);
        $followup=\App\Models\CrmFollowup::sole();$other=User::factory()->create(['owner_id'=>$this->admin->id])->syncRoles('Cliente');
        $incoming->thread->update(['client_id'=>$other->id]);app(\App\Services\CrmFollowupService::class)->process($followup->id);
        $this->assertSame('source_unavailable',$followup->fresh()->error_code);$this->assertSame(0,\App\Models\Task::count());$this->assertCount(0,$this->messages());
        $this->actingAs($this->seller)->get(route('communications.followups.show',$followup))->assertForbidden();
        $this->actingAs($this->admin)->get(route('communications.followups.show',$followup))->assertOk()->assertDontSee('No divulgar al otro contacto.');
    }

    private function sharedMailbox(bool $tested=true): \App\Services\SharedCommunicationMail
    {
        foreach (['host'=>'smtp.example.test','port'=>'587','encryption'=>'tls','username'=>'app@sefaruniversal.eu','password'=>\Illuminate\Support\Facades\Crypt::encryptString('shared-private-password')] as $key=>$value) {
            \App\Models\Setting::set('communications.shared_smtp_'.$key,$value);
        }
        $service=$this->partialMock(\App\Services\SharedCommunicationMail::class);
        $service->shouldReceive('transport')->andReturnUsing(fn ()=>app(MailManager::class)->mailer('array')->getSymfonyTransport())->byDefault();
        \App\Models\Setting::set('communications.shared_enabled','1');
        \App\Models\Setting::set('communications.shared_tested_fingerprint',$tested?$service->fingerprint():'');
        return $service;
    }

    public function test_administrator_can_send_from_the_shared_mailbox_without_a_personal_account_even_when_ses_is_active(): void
    {
        $this->sharedMailbox();\App\Models\Setting::set('app_mail.provider','ses');$this->actingAs($this->admin);
        $this->get(route('crud.users.communications.index',$this->person))->assertOk()->assertSee('value="app" selected',false)->assertSee('Enviar correo');
        $payload=['client_id'=>$this->person->id,'request_id'=>(string)Str::uuid(),'sender'=>'app','subject'=>'Su consulta','body'=>'Le acompañamos en su siguiente paso.',
            'from'=>'other@example.test','sender_account_id'=>123];
        $this->post(route('communications.send'),$payload)->assertRedirect();$this->post(route('communications.send'),$payload)->assertRedirect();
        $row=CommunicationMessage::sole();$this->assertNull($row->sender_account_id);$this->assertSame($this->admin->id,$row->created_by);$this->assertSame('app',data_get($row->headers,'sender'));
        $this->assertSame('sent',app(CommunicationService::class)->send($row));$this->assertSame('sent',app(CommunicationService::class)->send($row));$this->assertCount(1,$this->messages());
        $email=$this->messages()->sole()->getOriginalMessage();$this->assertSame('app@sefaruniversal.eu',$email->getFrom()[0]->getAddress());
        $this->assertSame('app@sefaruniversal.eu',$email->getReplyTo()[0]->getAddress());$this->assertSame($this->person->email,$email->getTo()[0]->getAddress());
        $this->assertStringContainsString('sefar-email-card',$email->getHtmlBody());$this->assertStringNotContainsString('shared-private-password',$email->toString());
        $this->assertSame('app_smtp',$row->fresh()->mailLog->provider);$this->assertSame('app@sefaruniversal.eu',$row->fresh()->sender_email);
        $this->account($this->admin);$payload['sender']='personal';$this->post(route('communications.send'),$payload)->assertStatus(409);
        $this->assertSame(1,CommunicationMessage::count());Http::assertNothingSent();
    }
    public function test_administrator_selects_either_identity_from_the_inbox_and_the_represented_profile(): void
    {
        $this->sharedMailbox();$this->account($this->admin);$this->actingAs($this->admin);
        $this->get(route('communications.index',['client'=>$this->person->id]))->assertOk()->assertSee('id="comms-sender"',false)->assertSee('value="app"',false)->assertSee('app@sefaruniversal.eu · Correo de la app');
        $this->get(route('crud.users.communications.index',$this->person))->assertOk()->assertSee('id="cos-comms-sender"',false)->assertSee('value="app"',false)->assertSee('Enviar correo');
        $this->post(route('crud.users.communications.send',$this->person),['request_id'=>(string)Str::uuid(),'sender'=>'app','subject'=>'Desde su ficha','body'=>'Su siguiente paso queda registrado.'])->assertRedirect();
        $shared=CommunicationMessage::sole();$this->assertSame('sent',app(CommunicationService::class)->send($shared));
        $this->post(route('communications.send'),['client_id'=>$this->person->id,'request_id'=>(string)Str::uuid(),'sender'=>'personal','subject'=>'Desde mi cuenta','body'=>'Un mensaje personal.'])->assertRedirect();
        $personal=CommunicationMessage::latest('id')->first();$this->assertSame('sent',app(CommunicationService::class)->send($personal));
        $this->assertSame($this->admin->email,$personal->fresh()->sender_email);$this->assertSame('seller_smtp',$personal->fresh()->mailLog->provider);
        $this->assertSame('app@sefaruniversal.eu',$shared->fresh()->sender_email);
        if ($folder=getenv('SEFAR_SHARED_SENDER_DIR')) {
            if (!is_dir($folder)) mkdir($folder,0777,true);
            $local=fn ($html)=>preg_replace_callback('~https?://[^/"\s]+/((?:css|js|vendor|img|fonts)/[^"\s<>]*)~',fn ($m)=>'file:///'.str_replace('\\','/',public_path()).'/'.$m[1],$html);
            file_put_contents($folder.'/inbox.html',$local($this->get(route('communications.index',['client'=>$this->person->id]))->getContent()));
            file_put_contents($folder.'/profile.html',$local($this->get(route('crud.users.communications.index',$this->person))->getContent()));
            file_put_contents($folder.'/shared-settings.html',$local($this->get(route('communications.settings'))->getContent()));
        }
    }
    public function test_a_seller_cannot_select_or_forge_the_shared_sender_and_revoking_admin_blocks_a_queued_send(): void
    {
        $this->sharedMailbox();$this->account();$this->actingAs($this->seller);
        $this->get(route('communications.index',['client'=>$this->person->id]))->assertOk()->assertDontSee('name="sender"',false);
        $this->get(route('crud.users.communications.index',$this->person))->assertOk()->assertDontSee('name="sender"',false);
        $payload=['client_id'=>$this->person->id,'request_id'=>(string)Str::uuid(),'sender'=>'app','subject'=>'No autorizado','body'=>'Mensaje'];
        $this->post(route('communications.send'),$payload)->assertForbidden();$this->post(route('crud.users.communications.send',$this->person),$payload)->assertForbidden();
        $this->post(route('communications.shared-account'),['action'=>'disconnect'])->assertForbidden();
        $thread=app(CommunicationService::class)->emailThread($this->person);
        $forged=app(CommunicationService::class)->enqueue($thread,['kind'=>'manual','created_by'=>$this->seller->id,'subject'=>'Forjado','body'=>'No enviar','headers'=>['sender'=>'app']],'forged-shared');
        $this->assertSame('failed',app(CommunicationService::class)->send($forged));$this->assertCount(0,$this->messages());
        $this->actingAs($this->admin)->post(route('communications.send'),$payload)->assertRedirect();$queued=CommunicationMessage::latest('id')->first();
        $this->admin->syncRoles('Ventas');$this->assertSame('failed',app(CommunicationService::class)->send($queued));$this->assertCount(0,$this->messages());
    }
    public function test_shared_configuration_requires_a_test_stays_encrypted_and_can_be_paused_before_delivery(): void
    {
        $service=$this->sharedMailbox(false);$this->assertFalse($service->ready());$this->actingAs($this->admin);
        $this->post(route('communications.send'),['client_id'=>$this->person->id,'request_id'=>(string)Str::uuid(),'sender'=>'app','subject'=>'Consulta','body'=>'Texto'])->assertSessionHasErrors('sender');
        $data=['action'=>'test','shared_host'=>'smtp.example.test','shared_port'=>587,'shared_encryption'=>'tls','shared_username'=>'app@sefaruniversal.eu','shared_password'=>''];
        $this->post(route('communications.shared-account'),$data)->assertSessionHasNoErrors()->assertRedirect();$this->assertTrue($service->ready());
        $message=$this->messages()->sole()->getOriginalMessage();$this->assertSame($this->admin->email,$message->getTo()[0]->getAddress());$this->assertSame('app@sefaruniversal.eu',$message->getFrom()[0]->getAddress());
        $this->assertNotSame('shared-private-password',\App\Models\Setting::get('communications.shared_smtp_password'));
        $this->get(route('communications.settings'))->assertOk()->assertSee('Correo compartido de la app')->assertDontSee('shared-private-password');
        $this->actingAs($this->seller)->get(route('communications.settings'))->assertOk()->assertDontSee('id="shared-mail"',false)->assertDontSee('shared-private-password');
        $this->actingAs($this->admin);$data['action']='save';$this->post(route('communications.shared-account'),$data)->assertSessionHasNoErrors();$this->assertTrue($service->ready());
        $this->post(route('communications.send'),['client_id'=>$this->person->id,'request_id'=>(string)Str::uuid(),'sender'=>'app','subject'=>'Pendiente','body'=>'En cola'])->assertRedirect();$queued=CommunicationMessage::sole();
        $this->post(route('communications.shared-account'),['action'=>'disconnect'])->assertRedirect();$this->assertFalse($service->ready());
        $this->assertSame('failed',app(CommunicationService::class)->send($queued));$this->assertCount(1,$this->messages());
    }
    public function test_changing_shared_credentials_invalidates_the_test_and_a_failed_test_does_not_reenable_it(): void
    {
        $service=$this->sharedMailbox();$this->actingAs($this->admin);
        $data=['action'=>'save','shared_host'=>'changed.example.test','shared_port'=>465,'shared_encryption'=>'ssl','shared_username'=>'app@sefaruniversal.eu','shared_password'=>'new-shared-private-password'];
        $this->post(route('communications.shared-account'),$data)->assertSessionHasNoErrors();$this->assertFalse($service->ready());
        $service->shouldReceive('transport')->andThrow(new \Symfony\Component\Mailer\Exception\TransportException('private test transport failure'))->once();
        $data['action']='test';$this->post(route('communications.shared-account'),$data)->assertSessionHasErrors('shared_mail')->assertSessionMissing('_old_input.shared_password');
        $this->assertFalse($service->ready());$this->assertCount(0,$this->messages());$this->assertSame(0,CommunicationMessage::count());
        $this->get(route('communications.settings'))->assertOk()->assertDontSee('new-shared-private-password')->assertDontSee('private test transport failure');
    }
    public function test_shared_smtp_can_reuse_the_central_google_mailbox_credentials_without_exposing_them(): void
    {
        config(['mail.mailers.smtp.username'=>'another@example.test','mail.mailers.smtp.password'=>'unrelated-smtp-password']);
        \App\Models\Setting::set('communications.imap_host','imap.gmail.com');\App\Models\Setting::set('communications.imap_username','app@sefaruniversal.eu');
        \App\Models\Setting::set('communications.imap_password',\Illuminate\Support\Facades\Crypt::encryptString('central-mail-password'));
        $service=app(\App\Services\SharedCommunicationMail::class);$settings=$service->settings();
        $this->assertSame('smtp.gmail.com',$settings['host']);$this->assertSame('central-mail-password',$settings['password']);$this->assertFalse($service->ready());
        $this->actingAs($this->admin)->get(route('communications.settings'))->assertOk()->assertSee('smtp.gmail.com')->assertDontSee('central-mail-password')->assertDontSee('unrelated-smtp-password');
        config(['mail.mailers.smtp.username'=>'app@sefaruniversal.eu','mail.mailers.smtp.host'=>'central-smtp.example.test','mail.mailers.smtp.password'=>'central-smtp-password']);
        $settings=$service->settings();$this->assertSame('central-smtp.example.test',$settings['host']);$this->assertSame('central-smtp-password',$settings['password']);
    }

    public function test_general_incoming_mail_uses_conversation_and_sent_quotes_and_copies_the_current_seller_once(): void
    {
        $delivery=$this->sent();$this->account();$captured=null;
        Http::fake(function ($request) use (&$captured) {
            $captured=json_decode($request['messages'][1]['content'],true);
            return Http::response(['choices'=>[['message'=>['content'=>json_encode(['classification'=>'help','confidence'=>99,'body'=>'Hemos recibido su consulta y podemos aclarar el alcance del presupuesto enviado.'])]]]]);
        });
        $row=app(CommunicationInboundEmail::class)->record(['from'=>$this->person->email,'message_id'=>'general-new@example.test','subject'=>'Una consulta',
            'body'=>'¿Podrían aclarar el presupuesto que me enviaron?']);
        $this->assertNull($row->quote_id);
        app(CommunicationInboundEmail::class)->record(['from'=>$this->person->email,'message_id'=>'general-new@example.test','body'=>'Duplicado']);
        $copy=CommunicationMessage::where('kind','inbound_copy')->sole();
        $this->assertSame([$this->seller->email],$copy->recipients);
        $task=DB::table('communication_automation_tasks')->where('message_id',$row->id)->first();
        app(\App\Services\CommunicationAutomation::class)->process($task->id);
        $this->assertSame($delivery->snapshot['number'],$captured['sent_quotes'][0]['number']);
        $this->assertStringContainsString('¿Podrían aclarar',json_encode($captured['conversation'],JSON_UNESCAPED_UNICODE));
        $reply=CommunicationMessage::where('kind','ai_reply')->sole();
        $this->assertSame('sent',$reply->status);$this->assertSame($this->seller->email,$reply->sender_email);
        $this->assertNotNull($row->fresh()->responded_at);$this->assertTrue($row->fresh()->attention_required);
        app(\App\Services\CommunicationAutomation::class)->process($task->id);$this->assertSame(1,CommunicationMessage::where('kind','ai_reply')->count());
        app(CommunicationService::class)->send($copy);$this->assertSame('sent',$copy->fresh()->status);
    }
    public function test_unread_is_distinct_from_attention_and_contacts_with_unread_mail_are_prioritized_within_scope(): void
    {
        $older=User::factory()->create(['email'=>'priority@example.test','owner_id'=>$this->seller->id])->syncRoles('Cliente');
        $row=app(CommunicationInboundEmail::class)->record(['from'=>$older->email,'message_id'=>'priority-message@example.test','body'=>'Necesito ayuda.']);
        $inbox=app(\App\Services\CommunicationInbox::class);
        $query=User::role('Cliente')->select('users.id','users.name');$inbox->prioritizeContacts($query,$this->seller);
        $this->assertSame($older->id,$query->first()->id);$this->assertSame(1,(int)$query->first()->unread_message_count);
        $this->assertSame(['unread'=>1,'unattended'=>1,'pending'=>1],$inbox->counts($this->seller));
        $this->actingAs($this->seller)->get(route('communications.index',['thread'=>$row->thread_id]))->assertOk();
        $this->assertSame(['unread'=>0,'unattended'=>1,'pending'=>1],$inbox->counts($this->seller));
        $this->post(route('communications.attention',$row))->assertRedirect();
        $this->get(route('communications.index',['folder'=>'attention']))->assertOk()->assertViewHas('threads',fn ($threads)=>$threads->total()===1);
        $this->post(route('communications.handled',$row))->assertRedirect();
        $this->assertSame(0,$inbox->counts($this->seller)['pending']);
        $this->get(route('communications.index',['folder'=>'handled']))->assertOk()->assertViewHas('threads',fn ($threads)=>$threads->total()===1);
    }
    public function test_reply_state_is_saved_even_if_a_worker_cached_the_schema_before_the_workflow_migration(): void
    {
        $incoming=app(CommunicationInboundEmail::class)->record(['from'=>$this->person->email,'message_id'=>'legacy-schema@example.test','body'=>'Necesito orientación.']);
        $outgoing=app(CommunicationService::class)->enqueue($incoming->thread,['kind'=>'manual','body'=>'Le acompañaremos.','reply_to_message_id'=>$incoming->id,
            'created_by'=>$this->seller->id,'sent_at'=>now(),'status'=>'sent'],'legacy-schema-response');
        $property=new \ReflectionProperty(\Illuminate\Database\Eloquent\Model::class,'guardableColumns');$before=$property->getValue();
        $legacy=array_values(array_diff(Schema::getColumnListing('communication_messages'),['read_at','read_by','responded_at','responded_by','response_message_id','attention_required']));
        $property->setValue(null,array_replace($before,[CommunicationMessage::class=>$legacy]));
        try {
            $inbox=app(\App\Services\CommunicationInbox::class);$inbox->classification($incoming,'help',99);
            $this->assertTrue($incoming->fresh()->attention_required);
            $inbox->replied($outgoing);$fresh=$incoming->fresh();
            $this->assertNotNull($fresh->responded_at);$this->assertNotNull($fresh->read_at);$this->assertNotNull($fresh->handled_at);
            $this->assertSame($outgoing->id,$fresh->response_message_id);$this->assertFalse($fresh->attention_required);
            $this->actingAs($this->seller)->post(route('communications.attention',$incoming))->assertRedirect();
            $this->assertTrue($incoming->fresh()->attention_required);$this->assertNull($incoming->fresh()->handled_at);
            $this->post(route('crud.users.communications.handled',[$this->person,$incoming]))->assertRedirect();
            $this->assertNotNull($incoming->fresh()->handled_at);$this->assertFalse($incoming->fresh()->attention_required);
        } finally { $property->setValue(null,$before); }
    }
    public function test_quote_opt_out_from_another_conversation_is_respected_by_the_general_ai_worker(): void
    {
        $this->artisan('migrate',['--path'=>['database/migrations/2026_12_15_140000_create_quote_email_opt_outs.php']])->assertSuccessful();
        app(\App\Services\CrmQuoteEmailPreferences::class)->block($this->person->email);
        $incoming=app(CommunicationInboundEmail::class)->record(['from'=>$this->person->email,'message_id'=>'opted-out-general@example.test','body'=>'Quisiera consultarles algo.']);
        $context=app(\App\Services\CommunicationConversationContext::class)->forMessage($incoming);$this->assertTrue($context['prior_unsubscribe']);
        $task=DB::table('communication_automation_tasks')->where('message_id',$incoming->id)->first();
        app(\App\Services\CommunicationAutomation::class)->process($task->id);
        $this->assertSame('review',DB::table('communication_automation_tasks')->where('id',$task->id)->value('status'));
        $this->assertTrue($incoming->fresh()->attention_required);$this->assertSame(0,CommunicationMessage::where('kind','ai_reply')->count());
        $this->assertSame(1,CommunicationMessage::where('kind','inbound_copy')->count());Http::assertNothingSent();
    }
    public function test_prompt_configuration_is_independent_from_mail_credentials_and_disabling_ai_keeps_seller_copies(): void
    {
        $this->actingAs($this->admin)->put(route('communications.prompts'),['reply_prompt'=>'Recuerda el historial y los servicios enviados.','summary_prompt'=>'Resumen corto.','auto_reply_enabled'=>0])->assertSessionHasNoErrors();
        $this->assertSame('Recuerda el historial y los servicios enviados.',app(\App\Services\CrmQuoteCommunicationAi::class)->prompt('reply'));
        $row=app(CommunicationInboundEmail::class)->record(['from'=>$this->person->email,'message_id'=>'ai-disabled@example.test','body'=>'Necesito ayuda.']);
        $task=DB::table('communication_automation_tasks')->where('message_id',$row->id)->first();
        app(\App\Services\CommunicationAutomation::class)->process($task->id);
        $this->assertSame(0,CommunicationMessage::where('kind','ai_reply')->count());
        $this->assertSame(1,CommunicationMessage::where('kind','inbound_copy')->count());Http::assertNothingSent();
        $this->actingAs($this->seller)->put(route('communications.prompts'),['reply_prompt'=>'Otro','summary_prompt'=>'Otro','auto_reply_enabled'=>1])->assertForbidden();
    }
    public function test_activity_dates_use_caracas_days_and_accept_an_upper_bound_without_a_start_date(): void
    {
        $thread=app(CommunicationService::class)->emailThread($this->person);
        $thread->update(['last_message_at'=>Carbon::parse('2026-12-18 00:30:00','America/Bogota')]);
        $this->actingAs($this->seller)->get(route('communications.index',['from'=>'2026-12-18','to'=>'2026-12-18']))
            ->assertOk()->assertViewHas('threads',fn ($threads)=>$threads->total()===1);
        $this->get(route('communications.index',['to'=>'2026-12-17']))->assertOk()->assertViewHas('threads',fn ($threads)=>$threads->total()===0);
        $this->getJson(route('communications.index',['from'=>'2026-12-18','to'=>'2026-12-17']))->assertUnprocessable();
    }

    public function test_owner_can_only_read_assigned_conversations_and_public_users_cannot_open_the_inbox(): void
    {
        $thread=app(CommunicationService::class)->emailThread($this->person);
        $other=User::factory()->create(['owner_id'=>$this->admin->id])->syncRoles('Cliente');
        $hidden=app(CommunicationService::class)->emailThread($other);
        $this->actingAs($this->seller)->get(route('communications.index',['thread'=>$thread->id]))->assertOk()->assertSee($this->person->email)->assertDontSee($other->email);
        $this->get(route('communications.index',['thread'=>$hidden->id]))->assertNotFound();
        $this->actingAs($this->person)->get(route('communications.index'))->assertForbidden();
        $this->actingAs($this->admin)->get(route('communications.index',['thread'=>$hidden->id]))->assertOk();
    }

    public function test_cos_communication_actions_are_bound_to_the_exact_client(): void
    {
        $ownThread = app(CommunicationService::class)->emailThread($this->person);
        $ownMessage = CommunicationMessage::create(['thread_id'=>$ownThread->id,'source_key'=>hash('sha256','cos-own-message'),'direction'=>'in','kind'=>'manual','status'=>'received','body'=>'Mensaje de este representado.','recipients'=>[]]);
        $otherClient = User::factory()->create(['owner_id'=>$this->seller->id])->syncRoles('Cliente');
        $otherThread = app(CommunicationService::class)->emailThread($otherClient);
        $otherMessage = CommunicationMessage::create(['thread_id'=>$otherThread->id,'source_key'=>hash('sha256','cos-other-message'),'direction'=>'in','kind'=>'manual','status'=>'received','body'=>'Mensaje de otro representado.','recipients'=>[]]);

        $this->actingAs($this->seller)
            ->get(route('crud.users.communications.index', [$this->person, 'thread'=>$ownThread->id]))
            ->assertOk()->assertSee('Mensaje de este representado.')->assertDontSee('Mensaje de otro representado.');
        $this->get(route('crud.users.communications.index', [$this->person, 'thread'=>$otherThread->id]))
            ->assertNotFound();
        $this
            ->post(route('crud.users.communications.handled', [$this->person, $otherMessage]))
            ->assertNotFound();
        $this->assertNull($otherMessage->fresh()->handled_at);
        $this->post(route('crud.users.communications.handled', [$this->person, $ownMessage]))
            ->assertRedirect();
        $this->assertNotNull($ownMessage->fresh()->handled_at);

        $this->account();
        $this->post(route('crud.users.communications.send', $this->person), [
            'request_id'=>(string)Str::uuid(), 'thread_id'=>$otherThread->id, 'subject'=>'Consulta', 'body'=>'Hola',
        ])->assertNotFound();
        $this->assertSame(2, CommunicationMessage::count());
    }
    public function test_cos_access_uses_the_same_owner_scope_as_the_global_inbox(): void
    {
        $access = app(\App\Services\CommunicationAccess::class);
        $other = User::factory()->create(['owner_id'=>$this->admin->id])->syncRoles('Cliente');
        $this->assertTrue($access->client($this->seller, $this->person));
        $this->assertFalse($access->client($this->seller, $other));
        $this->assertTrue($access->client($this->admin, $other));
        $this->assertFalse($access->client($this->person, $this->person));
        $this->assertFalse($access->client($this->seller, $this->admin));
        $this->actingAs($this->seller)->get(route('crud.users.communications.index', $other))->assertNotFound();
    }

    public function test_manual_mail_uses_the_actual_seller_address_and_branding_and_is_not_duplicated(): void
    {
        $account=$this->account(); $this->actingAs($this->seller);
        $payload=['client_id'=>$this->person->id,'request_id'=>(string)Str::uuid(),'subject'=>'Su próximo paso','body'=>'Respetado/a representado,'."\n\n".'Estamos a su disposición para ayudarle.'];
        $this->post(route('communications.send'),$payload)->assertRedirect();
        $this->post(route('communications.send'),$payload)->assertRedirect();
        $out=CommunicationMessage::sole(); $this->assertSame('sent',app(CommunicationService::class)->send($out));
        $this->assertSame('sent',app(CommunicationService::class)->send($out)); $this->assertCount(1,$this->messages());
        $email=$this->messages()->last()->getOriginalMessage();
        $this->assertSame($this->seller->email,$email->getFrom()[0]->getAddress());
        $this->assertSame('app@sefaruniversal.eu',$email->getReplyTo()[0]->getAddress());
        $this->assertStringContainsString('sefar-email-card',$email->getHtmlBody());
        $this->assertStringContainsString('max-width:600px',$email->getHtmlBody());
        $this->assertStringNotContainsString('private-mail-password',json_encode($account->toArray()));
        $this->assertNotSame('private-mail-password',$account->getRawOriginal('password'));
        $payload['body']='Otro mensaje'; $this->post(route('communications.send'),$payload)->assertStatus(409);
    }
    public function test_mail_cannot_be_sent_using_an_unverified_account_or_someone_elses_identity(): void
    {
        $this->account($this->admin); $this->actingAs($this->seller);
        $this->post(route('communications.send'),['client_id'=>$this->person->id,'request_id'=>(string)Str::uuid(),'subject'=>'Consulta','body'=>'Hola'])
            ->assertSessionHasErrors('body'); $this->assertCount(0,$this->messages());
        $account=$this->account(); $account->update(['smtp_host'=>'changed.example.test']); $this->assertFalse($account->fresh()->ready());
    }
    public function test_a_verified_seller_account_can_send_its_quote_without_ses_credentials(): void
    {
        $account=$this->account();
        config(['app_mail.ses.key'=>null,'app_mail.ses.secret'=>null]);
        $quote=$this->quote(); $quote->profile->update(['delivery_provider'=>'ses']);
        $this->assertTrue(app(CrmQuoteDeliveryService::class)->send($quote));
        $delivery=$quote->deliveries()->firstOrFail();
        $this->assertSame($account->id,$delivery->sender_account_id);
        $this->assertSame('seller_smtp',$delivery->mailLog->provider);
        $this->assertSame($this->seller->email,$this->messages()->last()->getOriginalMessage()->getFrom()[0]->getAddress());
    }
    public function test_owner_notice_has_its_own_mail_log_and_does_not_replace_the_represented_delivery(): void
    {
        $delivery=$this->sent(); $logId=$delivery->app_mail_log_id;
        $task=CrmQuoteAutomationTask::where('kind','seller_notice')->sole(); app(CrmQuoteAutomationService::class)->process($task->id);
        $this->assertSame('sent',$task->fresh()->status); $this->assertSame($logId,$delivery->fresh()->app_mail_log_id);
        $notice=CommunicationMessage::where('kind','seller_notice')->sole(); $this->assertSame([$this->seller->email],$notice->recipients);
        $this->assertCount(2,$this->messages()); $this->assertStringContainsString('Presupuesto enviado',$this->messages()->last()->getOriginalMessage()->getSubject());
    }
    public function test_reply_is_synchronized_once_and_stops_the_chase_before_ai_processing(): void
    {
        $delivery=$this->sent(); $row=$this->inbox($delivery,"Necesito ayuda.\n\nEl martes escribió:\n> Presupuesto completo");
        $again=$this->inbox($delivery,'duplicate'); $this->assertSame($row->id,$again->id);
        $this->assertSame('Necesito ayuda.',$row->body); $this->assertSame($delivery->crm_quote_id,$row->quote_id);
        $this->assertNotNull($delivery->quote->fresh()->profile->stopped_at); $this->assertNull($delivery->quote->fresh()->profile->next_followup_at);
        $this->actingAs($this->seller)->get(route('communications.index',['folder'=>'replies','thread'=>$row->thread_id]))->assertOk()->assertSee('Necesito ayuda.');
    }
    public function test_replies_with_only_attachments_are_saved_for_review_and_stop_reminders_without_ai(): void
    {
        $delivery=$this->sent();
        $row=$this->inbox($delivery,'','attachment-answer@example.test',['has_attachments'=>true,'content_unavailable'=>true]);
        $this->assertSame('received',$row->status);
        $this->assertNotNull($delivery->quote->fresh()->profile->responded_at);
        $this->assertFalse(CrmQuoteAutomationTask::where('kind','reply')->exists());
        $this->actingAs($this->seller)->get(route('communications.index',['thread'=>$row->thread_id]))->assertOk()
            ->assertSee('Contiene archivos adjuntos.')->assertSee('Respuesta recibida sin texto disponible.');
    }
    public function test_message_id_formatting_does_not_duplicate_an_answer_and_internal_notices_are_not_represented_replies(): void
    {
        $delivery=$this->sent();
        $row=$this->inbox($delivery,'Necesito ayuda.','<same-answer@example.test>');
        $this->assertSame($row->id,$this->inbox($delivery,'Duplicate','same-answer@example.test')->id);
        $task=CrmQuoteAutomationTask::where('kind','seller_notice')->sole();
        app(CrmQuoteAutomationService::class)->process($task->id);
        $notice=CommunicationMessage::where('kind','seller_notice')->sole();
        $staff=app(CommunicationInboundEmail::class)->record(['message_id'=>'seller-answer@example.test','from'=>$this->seller->email,
            'subject'=>'Re: '.$notice->subject,'body'=>'Gracias por avisarme.','in_reply_to'=>'<'.$notice->provider_message_id.'>']);
        $this->assertNull($staff);
        $this->assertSame(1,CommunicationMessage::where('direction','in')->count());
    }
    public function test_existing_brightbean_history_can_be_imported_without_sending_or_automating(): void
    {
        foreach (['whatsapp','telegram'] as $platform) BrightbeanMessage::create(['workspace_id'=>(string)Str::uuid(),'external_id'=>(string)Str::uuid(),
            'conversation_id'=>(string)Str::uuid(),'contact_id'=>(string)Str::uuid(),'connection_id'=>(string)Str::uuid(),'platform'=>$platform,
            'direction'=>'in','status'=>'sent','internal'=>false,'text'=>'Necesito información de mi expediente.','body'=>[],
            'contact'=>['email'=>$this->person->email],'source_created_at'=>now()->subDay(),'source_updated_at'=>now()]);
        $this->artisan('communications:import-history')->expectsOutput('Mensajes disponibles: 2')->assertSuccessful();
        $this->assertSame(0,CommunicationMessage::count());
        $this->artisan('communications:import-history',['--write'=>true,'--limit'=>1])->assertSuccessful();
        $this->artisan('communications:import-history',['--write'=>true])->assertSuccessful();
        $this->assertSame(2,CommunicationMessage::where('direction','in')->count());
        $this->assertSame(2,CommunicationThread::where('client_id',$this->person->id)->count());
        $this->assertSame(0,CrmQuoteAutomationTask::count());
        $this->assertCount(0,$this->messages());
    }
    public function test_interested_or_helpful_reply_gets_an_ai_answer_from_the_assigned_seller(): void
    {
        $this->account(); $delivery=$this->sent(); $incoming=$this->inbox($delivery); $this->ai('help');
        $task=CrmQuoteAutomationTask::where('kind','reply')->sole(); app(CrmQuoteAutomationService::class)->process($task->id);
        $this->assertSame('help',$incoming->fresh()->classification);
        $out=CommunicationMessage::where('kind','ai_reply')->sole(); $this->assertSame('sent',$out->status);
        $this->assertSame($incoming->id,$out->reply_to_message_id); $this->assertSame([$this->person->email],$out->recipients);
        $this->assertSame($this->seller->email,$this->messages()->last()->getOriginalMessage()->getFrom()[0]->getAddress());
        app(CrmQuoteAutomationService::class)->process($task->id); $this->assertSame(1,CommunicationMessage::where('kind','ai_reply')->count());
    }
    public function test_negative_reply_alerts_exactly_the_requested_team_and_does_not_send_a_sales_reply(): void
    {
        $delivery=$this->sent(); $incoming=$this->inbox($delivery,'No deseo continuar con el presupuesto.'); $this->ai('negative','');
        $task=CrmQuoteAutomationTask::where('kind','reply')->sole(); app(CrmQuoteAutomationService::class)->process($task->id);
        $alert=CommunicationMessage::where('kind','negative_alert')->sole(); $this->assertSame(config('communications.negative_alert_recipients'),$alert->recipients);
        $this->assertSame('sent',$alert->status); $this->assertSame('negative',$incoming->fresh()->classification);
        $this->assertSame('rejected',$delivery->quote->fresh()->status); $this->assertSame(0,CommunicationMessage::where('kind','ai_reply')->count());
        $this->assertStringContainsString('contrato',$alert->body); $this->assertStringContainsString('/users/'.$this->person->id.'/edit#mystatus',$alert->body);
    }
    public function test_automatic_email_does_not_start_an_ai_loop_or_stop_the_original_followups(): void
    {
        $delivery=$this->sent(); $incoming=$this->inbox($delivery,'Estoy fuera de la oficina.','automatic@example.test',['auto_submitted'=>'auto-replied']);
        $this->assertSame('automatic',$incoming->classification); $this->assertSame(0,CrmQuoteAutomationTask::where('kind','reply')->count());
        $this->assertNull($delivery->quote->fresh()->profile->stopped_at);
    }
    public function test_ambiguous_reply_stays_visible_for_human_review_without_an_automatic_answer(): void
    {
        $delivery=$this->sent(); $incoming=$this->inbox($delivery,'Quizá, veremos.'); $this->ai('unknown','');
        app(CrmQuoteAutomationService::class)->process(CrmQuoteAutomationTask::where('kind','reply')->sole()->id);
        $this->assertSame('unknown',$incoming->fresh()->classification); $this->assertSame(0,CommunicationMessage::where('kind','ai_reply')->count());
        $this->actingAs($this->seller)->get(route('communications.index',['folder'=>'review']))->assertOk()->assertSee($this->person->name);
    }
    public function test_view_or_pdf_queues_one_immediate_summary_but_a_pixel_and_staff_preview_do_not(): void
    {
        $delivery=$this->sent();
        $this->get(route('quotes.public.open',$delivery->token))->assertOk(); $this->assertSame(0,CrmQuoteAutomationTask::where('kind','activity')->count());
        $this->actingAs($this->admin)->get(route('quotes.public.show',$delivery->token))->assertOk(); $this->assertSame(0,CrmQuoteAutomationTask::where('kind','activity')->count());
        $this->actingAs($this->person)->get(route('quotes.public.show',$delivery->token))->assertOk();
        $this->get(route('quotes.public.pdf',$delivery->token))->assertOk(); $this->assertSame(1,CrmQuoteAutomationTask::where('kind','activity')->count());
        Http::fake(['openrouter.ai/*'=>Http::response(['choices'=>[['message'=>['content'=>json_encode(['body'=>'Le acompañamos con su estrategia jurídica. ¿Desea avanzar o necesita aclarar alguna duda?'])]]]])]);
        $task=CrmQuoteAutomationTask::where('kind','activity')->sole(); app(CrmQuoteAutomationService::class)->process($task->id);
        $this->assertSame('sent',$task->fresh()->status); $this->assertSame(1,$delivery->quote->fresh()->profile->followup_count);
        $followup=$delivery->quote->deliveries()->where('trigger','activity')->sole(); $this->assertStringContainsString('estrategia jurídica',$followup->message_body);
        $this->assertStringContainsString('Revisar mi presupuesto',$this->messages()->last()->getOriginalMessage()->getHtmlBody());
        $this->assertStringNotContainsString('está viendo',$this->messages()->last()->getOriginalMessage()->getHtmlBody());
        $this->get(route('quotes.public.show',$delivery->token))->assertOk(); $this->assertSame(1,CrmQuoteAutomationTask::where('kind','activity')->count());
        $this->assertSame(2,$delivery->quote->deliveries()->count());
    }
    public function test_paid_disabled_and_answered_quotes_do_not_receive_activity_followups(): void
    {
        foreach (['paid','disabled','answered'] as $case) {
            $delivery=$this->sent(); $quote=$delivery->quote;
            if ($case==='paid') $quote->update(['status'=>'paid']);
            elseif ($case==='disabled') $quote->profile->update(['followups_enabled'=>false]);
            else app(CrmQuoteDeliveryService::class)->response($quote,'interested','Sí',null,false);
            app(CrmQuoteAutomationService::class)->activity($delivery->fresh());
        }
        $this->assertSame(0,CrmQuoteAutomationTask::where('kind','activity')->count());
    }
    public function test_every_supported_brightbean_channel_syncs_inbound_and_preserves_a_deliberate_contact_link(): void
    {
        foreach (['whatsapp','instagram','facebook','telegram'] as $platform) {
            $message=BrightbeanMessage::create(['workspace_id'=>(string)Str::uuid(),'external_id'=>(string)Str::uuid(),'conversation_id'=>(string)Str::uuid(),
                'contact_id'=>(string)Str::uuid(),'connection_id'=>(string)Str::uuid(),'platform'=>$platform,'direction'=>'in','status'=>'received','internal'=>false,
                'text'=>'Respuesta desde '.$platform,'body'=>[],'contact'=>['email'=>$this->person->email], 'source_created_at'=>now(),'source_updated_at'=>now()]);
            app(CommunicationService::class)->syncBrightbean($message); app(CommunicationService::class)->syncBrightbean($message);
            $thread=CommunicationThread::where('channel',$platform)->sole(); $this->assertSame($this->person->id,$thread->client_id);
            $this->assertSame(1,$thread->messages()->count());
            $message->update(['contact'=>['email'=>$this->admin->email],'status'=>'deleted','text'=>null]); app(CommunicationService::class)->syncBrightbean($message);
            $this->assertSame($this->person->id,$thread->fresh()->client_id); $this->assertSame('',$thread->messages()->sole()->body);
        }
    }
    public function test_social_send_uses_the_existing_brightbean_outbox_and_never_claims_it_was_delivered(): void
    {
        $source=BrightbeanMessage::create(['workspace_id'=>(string)Str::uuid(),'external_id'=>(string)Str::uuid(),'conversation_id'=>(string)Str::uuid(),
            'contact_id'=>(string)Str::uuid(),'connection_id'=>(string)Str::uuid(),'platform'=>'whatsapp','direction'=>'in','status'=>'received','internal'=>false,
            'text'=>'Buenos días','body'=>[],'contact'=>['email'=>$this->person->email],'source_created_at'=>now(),'source_updated_at'=>now()]);
        app(CommunicationService::class)->syncBrightbean($source); $thread=CommunicationThread::sole();
        $this->actingAs($this->seller)->post(route('communications.send'),['thread_id'=>$thread->id,'request_id'=>(string)Str::uuid(),'body'=>'Gracias por escribirnos.'])->assertRedirect();
        $out=CommunicationMessage::where('direction','out')->sole(); $this->assertSame('queued',app(CommunicationService::class)->send($out));
        $bridge=BrightbeanOutboundMessage::sole(); $this->assertSame($thread->connection_id,$bridge->connection_id);
        $this->assertSame($thread->conversation_id,$bridge->conversation_id); $this->assertNull($out->fresh()->sent_at);
        Http::assertNothingSent();
    }
    public function test_account_test_and_settings_keep_credentials_private_and_prompts_are_editable(): void
    {
        $this->actingAs($this->seller)->post(route('communications.account'),['display_name'=>'Atención Sefar','smtp_host'=>'smtp.example.test','smtp_port'=>587,
            'encryption'=>'tls','username'=>$this->seller->email,'password'=>'private-new-password','action'=>'test'])->assertSessionHasNoErrors();
        $account=CommunicationMailAccount::sole(); $this->assertTrue($account->ready());
        $this->get(route('communications.settings'))->assertOk()->assertDontSee('private-new-password');
        $this->actingAs($this->admin)->put(route('communications.automation'),['summary_prompt'=>'Resumen breve por servicio','reply_prompt'=>'Respuesta breve y humana',
            'imap_host'=>'imap.gmail.com','imap_port'=>993,'imap_username'=>'app@sefaruniversal.eu','imap_folder'=>'INBOX','imap_password'=>'private-imap-password'])->assertSessionHasNoErrors();
        $this->assertSame('Resumen breve por servicio',app(\App\Services\CrmQuoteCommunicationAi::class)->prompt('summary'));
        $this->get(route('communications.settings'))->assertOk()->assertDontSee('private-imap-password');
    }

    public function test_a_changed_contact_email_or_revoked_assignment_blocks_a_queued_manual_message(): void
    {
        $this->account(); $thread=app(CommunicationService::class)->emailThread($this->person);
        $row=app(CommunicationService::class)->enqueue($thread,['body'=>'Información privada','subject'=>'Consulta','kind'=>'manual',
            'created_by'=>$this->seller->id,'sender_account_id'=>CommunicationMailAccount::sole()->id],'contact-change');
        $this->person->update(['email'=>'new-address@example.test']);
        $this->assertSame('failed',app(CommunicationService::class)->send($row)); $this->assertCount(0,$this->messages());
        $this->person->forceFill(['email'=>'represented@example.test','owner_id'=>$this->admin->id])->save();
        $this->assertSame($this->admin->id,(int)$this->person->fresh()->owner_id);
        $this->assertFalse(app(\App\Services\CommunicationAccess::class)->administrator($this->seller->fresh()));
        $this->assertFalse(app(\App\Services\CommunicationAccess::class)->scope(CommunicationThread::whereKey($thread->id),$this->seller->fresh())->exists());
        $row=app(CommunicationService::class)->enqueue($thread,['body'=>'Otro mensaje','subject'=>'Consulta','kind'=>'manual',
            'created_by'=>$this->seller->id,'sender_account_id'=>CommunicationMailAccount::sole()->id],'assignment-change');
        $this->assertSame('manual',$row->kind); $this->assertSame($this->seller->id,(int)$row->created_by);
        $this->assertSame('failed',app(CommunicationService::class)->send($row)); $this->assertCount(0,$this->messages());
    }
    public function test_unknown_smtp_outcome_is_not_retried_or_sent_using_the_general_account(): void
    {
        $account=$this->account(); $thread=app(CommunicationService::class)->emailThread($this->person);
        $transport=\Mockery::mock(\Symfony\Component\Mailer\Transport\TransportInterface::class);
        $transport->shouldReceive('send')->once()->andThrow(new \Symfony\Component\Mailer\Exception\TransportException('Private SMTP details'));
        $this->partialMock(SellerMailAccountService::class)->shouldReceive('transport')->andReturn($transport);
        $row=app(CommunicationService::class)->enqueue($thread,['body'=>'Texto','subject'=>'Consulta','kind'=>'manual','created_by'=>$this->seller->id,'sender_account_id'=>$account->id],'smtp-timeout');
        $this->assertSame('uncertain',app(CommunicationService::class)->send($row));
        $this->assertSame('uncertain',app(CommunicationService::class)->send($row)); $this->assertCount(0,$this->messages());
    }
    public function test_legacy_ses_reply_matches_the_reference_without_relying_on_an_outbound_mirror(): void
    {
        $delivery=$this->sent(); $delivery->mailLog->update(['provider'=>'ses','provider_message_id'=>'ses-original-reference']);
        CommunicationMessage::query()->delete();
        $row=app(CommunicationInboundEmail::class)->record(['from'=>$this->person->email,'message_id'=>'legacy-answer@example.test','subject'=>'Re: Conoce tu expediente',
            'body'=>'Quisiera que me llamen.','in_reply_to'=>'<ses-original-reference@us-east-1.amazonses.com>']);
        $this->assertSame($delivery->crm_quote_id,$row->quote_id);
        $other=User::factory()->create(['email'=>'other@example.test'])->syncRoles('Cliente');
        $wrong=app(CommunicationInboundEmail::class)->record(['from'=>$other->email,'message_id'=>'wrong-sender@example.test','subject'=>'Re: '.$delivery->snapshot['number'],
            'body'=>'Mensaje de otra persona','in_reply_to'=>'<ses-original-reference@us-east-1.amazonses.com>']);
        $this->assertNull($wrong->quote_id); $this->assertSame($other->id,$wrong->thread->client_id);
    }
    public function test_dashboard_cards_filter_matching_quotes_and_keep_negative_answers_separate_from_mail_failures(): void
    {
        $delivered=$this->sent(); $delivered->mailLog->update(['status'=>'delivered','delivered_at'=>now()]);
        $bounced=$this->sent(); $bounced->mailLog->update(['status'=>'bounced','bounced_at'=>now()]);
        $negative=$this->sent(); app(CrmQuoteDeliveryService::class)->response($negative->quote,'rejected','No deseo continuar.',null,false);
        $uncertain=$this->sent(); $uncertain->update(['status'=>'uncertain']);
        $uncertain->mailLog->update(['status'=>'failed','error_code'=>'transport_error','provider_message_id'=>null,'accepted_at'=>null]);
        $this->actingAs($this->admin);
        $page=$this->get(route('crm.quotes.dashboard'))->assertOk()->assertSee('Presupuestos enviados')->assertSee('Correos no entregados');
        $stats=$page->viewData('dashboard')['stats']; $this->assertSame(3,$stats['sent']); $this->assertSame(1,$stats['delivered']); $this->assertSame(1,$stats['undelivered']);
        $found=$this->get(route('crm.quotes.dashboard',['focus'=>'undelivered']))->assertOk()->viewData('dashboard')['quotes'];
        $this->assertSame([$bounced->crm_quote_id],$found->getCollection()->modelKeys());
        $found=$this->get(route('crm.quotes.dashboard',['focus'=>'delivered']))->assertOk()->viewData('dashboard')['quotes'];
        $this->assertSame([$delivered->crm_quote_id],$found->getCollection()->modelKeys());
        $issues=$this->get(route('crm.quotes.dashboard',['focus'=>'mail_issue']))->assertOk()->viewData('dashboard')['quotes'];
        $this->assertContains($uncertain->crm_quote_id,$issues->getCollection()->modelKeys());
    }
    public function test_form_responses_are_in_the_inbox_and_negative_alerts_are_deduplicated(): void
    {
        $delivery=$this->sent();
        $this->post(route('quotes.public.response',$delivery->token),['kind'=>'rejected','message'=>'No me interesa.'])->assertRedirect();
        $this->post(route('quotes.public.response',$delivery->token),['kind'=>'rejected','message'=>'No me interesa.'])->assertRedirect();
        $this->assertSame(1,CommunicationMessage::where('direction','in')->count());
        $task=CrmQuoteAutomationTask::where('kind','reply')->sole(); app(CrmQuoteAutomationService::class)->process($task->id);
        $this->assertSame(1,CommunicationMessage::where('kind','negative_alert')->count());
        $this->assertStringContainsString('Sistemas',CommunicationMessage::where('kind','negative_alert')->sole()->body);
    }
    public function test_quote_reply_list_previews_the_customer_answer_instead_of_a_later_outgoing_message(): void
    {
        $delivery=$this->sent();
        $reply=$this->inbox($delivery,'Necesito aclarar el alcance antes de pagar.');
        $reply->update(['classification'=>'help']);
        CommunicationMessage::create(['thread_id'=>$reply->thread_id,'direction'=>'out','kind'=>'manual','status'=>'sent',
            'body'=>'Último aviso del vendedor','source_key'=>'later-outgoing','recipients'=>[],'sent_at'=>now()]);
        CommunicationMessage::create(['thread_id'=>$reply->thread_id,'direction'=>'in','kind'=>'manual','status'=>'deleted',
            'quote_id'=>$delivery->crm_quote_id,'body'=>'Respuesta eliminada','source_key'=>'deleted-reply','recipients'=>[]]);
        $other=User::factory()->create(['email'=>'bounce-only@example.test','owner_id'=>$this->seller->id])->syncRoles('Cliente');
        $bounced=$this->sent($this->quote($other)); $bounced->mailLog->update(['status'=>'bounced','bounced_at'=>now()]);
        $page=$this->actingAs($this->admin)->get(route('communications.index',['folder'=>'replies']))->assertOk();
        $threads=$page->viewData('threads');
        $this->assertSame(1,$threads->total());
        $this->assertSame($reply->id,$threads->first()->latestQuoteReply->id);
        $this->assertStringContainsString('Necesito aclarar el alcance',$threads->first()->latestQuoteReply->body);
        $page->assertSee('Necesita ayuda')->assertSee('Sin atender')->assertDontSee('bounce-only@example.test');
        $outsider=User::factory()->create()->syncRoles('Ventas');
        $hidden=$this->actingAs($outsider)->get(route('communications.index',['folder'=>'replies']));
        if ($hidden->status()===200) $this->assertSame(0,$hidden->viewData('threads')->total());
        else $hidden->assertForbidden();
    }
    public function test_multiple_whatsapp_numbers_keep_separate_filters_aliases_and_contact_tabs(): void
    {
        $workspace=(string)Str::uuid(); $connection=(string)Str::uuid();
        $first=CommunicationThread::create(['identity'=>'multi-number-one','channel'=>'whatsapp','client_id'=>$this->person->id,
            'workspace_id'=>$workspace,'connection_id'=>$connection,'conversation_id'=>(string)Str::uuid(),'last_message_at'=>now()]);
        $second=CommunicationThread::create(['identity'=>'multi-number-two','channel'=>'whatsapp','client_id'=>$this->person->id,
            'workspace_id'=>$workspace,'connection_id'=>(string)Str::uuid(),'conversation_id'=>(string)Str::uuid(),'last_message_at'=>now()]);
        $otherPerson=User::factory()->create(['owner_id'=>$this->admin->id])->syncRoles('Cliente');
        $other=CommunicationThread::create(['identity'=>'multi-number-other-workspace','channel'=>'whatsapp','client_id'=>$otherPerson->id,
            'workspace_id'=>(string)Str::uuid(),'connection_id'=>$connection,'conversation_id'=>(string)Str::uuid(),'last_message_at'=>now()]);
        $accounts=app(\App\Services\CommunicationChannelAccounts::class);
        $key=$accounts->key($workspace,$connection,'whatsapp');
        $this->actingAs($this->admin)->get(route('communications.channel-accounts'))->assertOk()->assertSee('Números y redes sociales');
        $this->put(route('communications.channel-accounts.update',$key),['label'=>'WhatsApp Ventas'])->assertRedirect();
        $this->assertStringNotContainsString('WhatsApp Ventas',\App\Models\Setting::get('communications.channel_label.'.$key));
        $page=$this->get(route('communications.index',['account'=>$key,'thread'=>$first->id]))->assertOk()->assertSee('WhatsApp Ventas');
        $this->assertSame([$first->id],$page->viewData('threads')->getCollection()->modelKeys());
        $this->assertCount(2,$page->viewData('channels')->get('whatsapp'));
        $this->assertCount(3,$page->viewData('channelAccounts'));
        $this->get(route('communications.index',['account'=>$key,'thread'=>$second->id]))->assertStatus(422);
        $this->actingAs($this->seller);
        $visible=$accounts->forUser($this->seller); $this->assertCount(2,$visible);
        $this->assertFalse($visible->has($accounts->key($other->workspace_id,$connection,'whatsapp')));
        $this->put(route('communications.channel-accounts.update',$key),['label'=>'Intento de cambio'])->assertForbidden();
        $this->get(route('communications.index',['account'=>$accounts->key($other->workspace_id,$connection,'whatsapp')]))->assertNotFound();
    }
    public function test_historical_responses_are_imported_during_migration_without_creating_automation_tasks(): void
    {
        $delivery=$this->sent(); app(CrmQuoteDeliveryService::class)->response($delivery->quote,'question','Necesito revisar el alcance.',null,false);
        $migration=require database_path('migrations/2026_12_04_140000_create_communications_and_quote_automations.php');
        $migration->down(); $migration->up();
        $incoming=CommunicationMessage::where('direction','in')->sole(); $this->assertSame('Necesito revisar el alcance.',$incoming->body);
        $this->assertSame('help',$incoming->classification); $this->assertDatabaseCount('crm_quote_automation_tasks',0);
        $this->assertCount(1,$this->messages());
    }

    public function test_brightbean_ingestion_acknowledgement_and_delivery_updates_keep_one_shared_history(): void
    {
        $api=app(\App\Http\Controllers\Api\BrightbeanController::class);
        $payload=['workspace_id'=>(string)Str::uuid(),'external_id'=>(string)Str::uuid(),'conversation_id'=>(string)Str::uuid(),
            'contact_id'=>(string)Str::uuid(),'connection_id'=>(string)Str::uuid(),'platform'=>'whatsapp','direction'=>'in','status'=>'sent','internal'=>false,
            'text'=>'Necesito información','body'=>[],'contact'=>['email'=>$this->person->email],'source_created_at'=>now()->toISOString(),'source_updated_at'=>now()->toISOString()];
        $api->sync(\Illuminate\Http\Request::create('/api/brightbean/messages','POST',['messages'=>[$payload]]));
        $thread=CommunicationThread::sole(); $this->assertSame(1,$thread->messages()->count());
        $this->actingAs($this->seller)->post(route('communications.send'),['thread_id'=>$thread->id,'request_id'=>(string)Str::uuid(),'body'=>'Le ayudaremos con mucho gusto.'])->assertRedirect();
        $out=CommunicationMessage::where('direction','out')->sole(); app(CommunicationService::class)->send($out);
        $claimed=$api->claim(\Illuminate\Http\Request::create('/api/brightbean/outbox/claim','POST',['workspace_id'=>$payload['workspace_id']]))->getData(true)['data'];
        $this->assertCount(1,$claimed); $external=(string)Str::uuid();
        $api->acknowledge(\Illuminate\Http\Request::create('/api/brightbean/outbox/ack','POST',['workspace_id'=>$payload['workspace_id'],
            'lease_token'=>$claimed[0]['lease_token'],'status'=>'submitted','external_id'=>$external]),BrightbeanOutboundMessage::sole());
        $this->assertSame('submitted',$out->fresh()->status);
        $this->assertNull($thread->messages()->where('direction','in')->first()->responded_at);
        $payload['external_id']=$external; $payload['direction']='out'; $payload['status']='delivered'; $payload['text']='Le ayudaremos con mucho gusto.';
        $api->sync(\Illuminate\Http\Request::create('/api/brightbean/messages','POST',['messages'=>[$payload]]));
        $this->assertSame('delivered',$out->fresh()->status); $this->assertSame(2,$thread->messages()->count());
        $this->assertNotNull($thread->messages()->where('direction','in')->first()->responded_at);
        $this->get(route('communications.index',['folder'=>'answered']))->assertOk()->assertViewHas('threads',fn ($threads)=>$threads->total()===1);
    }
    public function test_a_new_form_response_has_its_own_identity_while_replaying_the_same_submission_is_idempotent(): void
    {
        $delivery=$this->sent(); $key=(string)Str::uuid();
        $body=['kind'=>'question','message'=>'Necesito ayuda.','response_key'=>$key];
        $this->post(route('quotes.public.response',$delivery->token),$body)->assertRedirect();
        $this->post(route('quotes.public.response',$delivery->token),$body)->assertRedirect();
        $this->assertSame(1,CommunicationMessage::where('direction','in')->count());
        $body['response_key']=(string)Str::uuid(); $this->post(route('quotes.public.response',$delivery->token),$body)->assertRedirect();
        $this->assertSame(2,CommunicationMessage::where('direction','in')->count());
    }
    public function test_mailbox_connection_test_is_explicit_and_does_not_import_or_answer_messages(): void
    {
        $this->partialMock(\App\Services\CommunicationMailbox::class)->shouldReceive('testConnection')->once()->andReturnNull();
        $this->actingAs($this->admin)->put(route('communications.automation'),['summary_prompt'=>'Resumen breve','reply_prompt'=>'Respuesta breve',
            'imap_host'=>'imap.gmail.com','imap_port'=>993,'imap_username'=>'app@sefaruniversal.eu','imap_folder'=>'INBOX','imap_password'=>'fixture-secret','action'=>'test'])
            ->assertSessionHasNoErrors()->assertSessionHas('success');
        $this->assertDatabaseCount('communication_messages',0); Http::assertNothingSent(); $this->assertCount(0,$this->messages());
    }
    public function test_secure_mailbox_imports_a_reply_in_read_only_mode_without_fetching_attachments(): void
    {
        $delivery = $this->sent();
        $localMessageId = $delivery->mailLog->provider_message_id;
        $atom=fn ($value)=>new \DirectoryTree\ImapEngine\Connection\Tokens\Atom((string)$value);
        $number=fn ($value)=>new \DirectoryTree\ImapEngine\Connection\Tokens\Number((string)$value);
        $nil=fn ()=>new \DirectoryTree\ImapEngine\Connection\Tokens\Nil('NIL');
        $list=fn ($tokens)=>new \DirectoryTree\ImapEngine\Connection\Responses\Data\ListData($tokens);
        $untagged=fn ($tokens)=>new \DirectoryTree\ImapEngine\Connection\Responses\UntaggedResponse($tokens);
        $fetch=fn ($key,$value)=>new \DirectoryTree\ImapEngine\Collections\ResponseCollection([
            $untagged([$atom('*'),$number(1),$atom('FETCH'),$list([$atom('UID'),$number(101),$atom($key),$value])]),
        ]);
        $raw="From: represented@example.test\r\nSubject: Consulta\r\nReferences: <external-parent@example.test> <{$localMessageId}>\r\nIn-Reply-To: <external-one@example.test> <external-two@example.test>\r\nMessage-ID: <secure-reply@example.test>\r\nDate: Fri, 04 Dec 2026 18:00:00 +0000\r\n\r\n";
        $body='Hola, necesito ayuda.';
        $textPart=$list([$atom('TEXT'),$atom('PLAIN'),$list([$atom('CHARSET'),$atom('UTF-8')]),$nil(),$nil(),$atom('7BIT'),$number(strlen($body)),$number(1)]);
        $attachmentPart=$list([$atom('APPLICATION'),$atom('PDF'),$nil(),$nil(),$nil(),$atom('BASE64'),$number(9000000),$nil(),$nil(),$list([$atom('ATTACHMENT'),$nil()])]);
        $structure=$list([$textPart,$attachmentPart,$atom('MIXED')]);
        $connection=\Mockery::mock(\DirectoryTree\ImapEngine\Connection\ConnectionInterface::class);
        $connection->shouldReceive('examine')->twice()->with('INBOX')->andReturn(new \DirectoryTree\ImapEngine\Collections\ResponseCollection());
        $connection->shouldReceive('status')->twice()->with('INBOX')->andReturn($untagged([$atom('*'),$atom('STATUS'),$atom('INBOX'),$list([$atom('UIDVALIDITY'),$number(1234)])]));
        $connection->shouldReceive('search')->once()->with(['SINCE','27-Nov-2026'])->andReturn($untagged([$atom('*'),$atom('SEARCH'),$number(101)]));
        $connection->shouldReceive('search')->once()->with(['UID','102:*'])->andReturn($untagged([$atom('*'),$atom('SEARCH'),$number(101)]));
        $connection->shouldReceive('bodyHeader')->once()->with(101)->andReturn($fetch('[HEADER]',$atom($raw)));
        $connection->shouldReceive('bodyStructure')->once()->with(101)->andReturn($fetch('BODYSTRUCTURE',$structure));
        $connection->shouldReceive('bodyPart')->once()->with('1',101,true)->andReturn($fetch('[1]',$atom($body)));
        $connection->shouldReceive('fetch')->once()->with(['INTERNALDATE'],[101])->andReturn($fetch('INTERNALDATE',$atom('04-Dec-2026 18:00:00 +0000')));
        $connection->shouldNotReceive('store');
        $mailbox=\Mockery::mock(\DirectoryTree\ImapEngine\Mailbox::class);
        $mailbox->shouldReceive('connection')->andReturn($connection);
        $mailbox->shouldReceive('disconnect')->twice();
        $service=\Mockery::mock(\App\Services\SecureCommunicationMailbox::class)->makePartial()->shouldAllowMockingProtectedMethods();
        $service->shouldReceive('connect')->twice()->andReturn($mailbox);
        $settings=['host'=>'imap.gmail.com','port'=>993,'username'=>'app@sefaruniversal.eu','password'=>'fixture-secret','folder'=>'INBOX','lookback_days'=>7,'limit'=>50];

        $this->assertSame(1,$service->sync($settings));
        $received=CommunicationMessage::where('direction','in')->sole();
        $this->assertSame($this->person->email,$received->sender_email);
        $this->assertSame($body,$received->body);
        $this->assertSame($delivery->id, $received->quote_delivery_id);
        $this->assertStringContainsString($localMessageId, $received->headers['references']);
        $this->assertStringContainsString('external-two@example.test', $received->headers['in_reply_to']);
        $this->assertTrue($received->headers['has_attachments']);
        $this->assertFalse($received->headers['content_unavailable']);
        $cursor='communications.imap_cursor.'.hash('sha256','imap.gmail.com|app@sefaruniversal.eu|INBOX|1234');
        $this->assertSame('101',\App\Models\Setting::get($cursor));
        $this->assertNotEmpty(\App\Models\Setting::get('communications.imap_last_sync'));
        $this->assertSame(0,$service->sync($settings));
        $this->assertSame(1,CommunicationMessage::where('direction','in')->count());
        Http::assertNothingSent(); $this->assertCount(1,$this->messages());
    }
    public function test_gmail_connection_test_uses_the_sni_capable_client(): void
    {
        $secure=$this->mock(\App\Services\SecureCommunicationMailbox::class);
        $secure->shouldReceive('testConnection')->once()->with(\Mockery::on(fn ($settings)=>
            $settings['host']==='imap.gmail.com' && (int)$settings['port']===993 && $settings['folder']==='INBOX'
        ));
        $this->actingAs($this->admin)->put(route('communications.automation'),['summary_prompt'=>'Resumen breve','reply_prompt'=>'Respuesta breve',
            'imap_host'=>'imap.gmail.com','imap_port'=>993,'imap_username'=>'app@sefaruniversal.eu','imap_folder'=>'INBOX','imap_password'=>'fixture-secret','action'=>'test'])
            ->assertSessionHasNoErrors()->assertSessionHas('success');
        $this->assertNotEmpty(\App\Models\Setting::get('communications.imap_tested_at'));
        $this->assertDatabaseCount('communication_messages',0); Http::assertNothingSent(); $this->assertCount(0,$this->messages());
    }
    public function test_secure_mailbox_keeps_its_cursor_when_a_message_cannot_be_read(): void
    {
        $atom=fn ($value)=>new \DirectoryTree\ImapEngine\Connection\Tokens\Atom((string)$value);
        $number=fn ($value)=>new \DirectoryTree\ImapEngine\Connection\Tokens\Number((string)$value);
        $list=fn ($tokens)=>new \DirectoryTree\ImapEngine\Connection\Responses\Data\ListData($tokens);
        $untagged=fn ($tokens)=>new \DirectoryTree\ImapEngine\Connection\Responses\UntaggedResponse($tokens);
        $connection=\Mockery::mock(\DirectoryTree\ImapEngine\Connection\ConnectionInterface::class);
        $connection->shouldReceive('examine')->once()->with('INBOX')->andReturn(new \DirectoryTree\ImapEngine\Collections\ResponseCollection());
        $connection->shouldReceive('status')->once()->with('INBOX')->andReturn($untagged([$atom('*'),$atom('STATUS'),$atom('INBOX'),$list([$atom('UIDVALIDITY'),$number(1234)])]));
        $connection->shouldReceive('search')->once()->with(['SINCE','27-Nov-2026'])->andReturn($untagged([$atom('*'),$atom('SEARCH'),$number(101)]));
        $connection->shouldReceive('bodyHeader')->once()->with(101)->andThrow(new \RuntimeException('fixture read failure'));
        $connection->shouldNotReceive('store');
        $mailbox=\Mockery::mock(\DirectoryTree\ImapEngine\Mailbox::class);
        $mailbox->shouldReceive('connection')->andReturn($connection);
        $mailbox->shouldReceive('disconnect')->once();
        $service=\Mockery::mock(\App\Services\SecureCommunicationMailbox::class)->makePartial()->shouldAllowMockingProtectedMethods();
        $service->shouldReceive('connect')->once()->andReturn($mailbox);
        $settings=['host'=>'imap.gmail.com','port'=>993,'username'=>'app@sefaruniversal.eu','password'=>'fixture-secret','folder'=>'INBOX','lookback_days'=>7,'limit'=>50];

        try { $service->sync($settings); $this->fail('The failed message must be retried.'); }
        catch (\RuntimeException $exception) { $this->assertSame('fixture read failure',$exception->getMessage()); }
        $cursor='communications.imap_cursor.'.hash('sha256','imap.gmail.com|app@sefaruniversal.eu|INBOX|1234');
        $this->assertEmpty(\App\Models\Setting::get($cursor));
        $this->assertEmpty(\App\Models\Setting::get('communications.imap_last_sync'));
        $this->assertDatabaseCount('communication_messages',0);
    }
    public function test_mailbox_connection_test_displays_a_safe_diagnostic_without_flashing_credentials(): void
    {
        $this->partialMock(\App\Services\CommunicationMailbox::class)->shouldReceive('testConnection')->once()
            ->andThrow(new \App\Exceptions\CommunicationMailboxConnectionException('authentication'));
        $this->actingAs($this->admin)->from(route('communications.settings'))->put(route('communications.automation'),[
            'summary_prompt'=>'Resumen breve','reply_prompt'=>'Respuesta breve','imap_host'=>'imap.gmail.com','imap_port'=>993,
            'imap_username'=>'app@sefaruniversal.eu','imap_folder'=>'INBOX','imap_password'=>'fixture-secret','action'=>'test',
        ])->assertRedirect(route('communications.settings'))->assertSessionHasErrors(['mailbox'=>'El servidor de correo rechazó el acceso. Revisa el usuario, la contraseña de aplicación y las restricciones de acceso IMAP de la organización.'])
            ->assertSessionMissing('_old_input.imap_password');
        $this->get(route('communications.settings'))->assertOk()->assertSee('El servidor de correo rechazó el acceso.')->assertDontSee('fixture-secret');
        $this->assertDatabaseCount('communication_messages',0); Http::assertNothingSent(); $this->assertCount(0,$this->messages());
    }
    public function test_mailbox_connection_test_reports_when_the_password_is_missing(): void
    {
        config(['communications.imap.password'=>null]);
        $this->actingAs($this->admin)->from(route('communications.settings'))->put(route('communications.automation'),[
            'summary_prompt'=>'Resumen breve','reply_prompt'=>'Respuesta breve','imap_host'=>'imap.gmail.com','imap_port'=>993,
            'imap_username'=>'app@sefaruniversal.eu','imap_folder'=>'INBOX','action'=>'test',
        ])->assertRedirect(route('communications.settings'))->assertSessionHasErrors([
            'mailbox'=>'Falta la contraseña de aplicación del buzón o no se puede descifrar. Introdúcela nuevamente.',
        ]);
    }
    public function test_unexpected_mailbox_errors_do_not_expose_provider_details(): void
    {
        $this->partialMock(\App\Services\CommunicationMailbox::class)->shouldReceive('testConnection')->once()
            ->andThrow(new \RuntimeException('private-provider-response fixture-secret'));
        $this->actingAs($this->admin)->from(route('communications.settings'))->put(route('communications.automation'),[
            'summary_prompt'=>'Resumen breve','reply_prompt'=>'Respuesta breve','imap_host'=>'imap.gmail.com','imap_port'=>993,
            'imap_username'=>'app@sefaruniversal.eu','imap_folder'=>'INBOX','imap_password'=>'fixture-secret','action'=>'test',
        ])->assertRedirect(route('communications.settings'))->assertSessionHasErrors('mailbox')->assertSessionMissing('_old_input.imap_password');
        $this->get(route('communications.settings'))->assertOk()->assertSee('no se identificó la causa')
            ->assertDontSee('private-provider-response')->assertDontSee('fixture-secret');
    }
    public function test_mailbox_sync_failure_is_visible_without_exposing_provider_errors(): void
    {
        $this->mock(\App\Services\CommunicationMailbox::class)->shouldReceive('sync')->once()->andThrow(new \RuntimeException('private-provider-response'));
        $this->artisan('communications:process',['--sync-mailbox'=>true])->assertSuccessful();
        $this->assertNotEmpty(\App\Models\Setting::get('communications.imap_last_error_at'));
        // A new request resolves the real mailbox service again.
        $this->app->forgetInstance(\App\Services\CommunicationMailbox::class);
        $this->actingAs($this->admin)->get(route('communications.settings'))->assertOk()
            ->assertSee('El último intento de sincronización no se pudo completar.')->assertDontSee('private-provider-response');
    }
    public function test_activity_and_scheduled_followups_share_the_same_three_message_limit(): void
    {
        $delivery=$this->sent(); Http::fake(['openrouter.ai/*'=>Http::response(['choices'=>[['message'=>['content'=>json_encode(['body'=>'Nuestro equipo puede aclarar sus dudas sobre el servicio presupuestado. ¿Desea continuar?'])]]]])]);
        app(CrmQuoteAutomationService::class)->activity($delivery);
        app(CrmQuoteAutomationService::class)->process(CrmQuoteAutomationTask::where('kind','activity')->sole()->id);
        for ($i=0;$i<3;$i++) { Carbon::setTestNow(now()->addDays(15)); $this->artisan('followups:crm-quotes')->assertExitCode(0); }
        $this->assertSame(3,$delivery->quote->fresh()->profile->followup_count);
        $this->assertSame('limit_reached',$delivery->quote->fresh()->profile->stop_reason);
        $this->assertSame(4,$delivery->quote->deliveries()->count());
    }
    public function test_the_unified_inbox_renders_the_conversation_channels_and_branded_reply(): void
    {
        $this->person->forceFill(['name'=>'María Fernández'])->save(); $this->seller->forceFill(['name'=>'Alejandro Díaz'])->save(); $this->account();
        $delivery=$this->sent();
        $this->inbox($delivery,'Buenos días. Me gustaría entender mejor qué incluye la primera fase y cómo podemos avanzar.');
        $this->ai('help','Respetada María,'."\n\n".'La primera fase corresponde a la defensa administrativa de su solicitud. Nuestro equipo puede aclarar el alcance de la propuesta y acompañarle en el siguiente paso.'."\n\n".'Puede revisar su presupuesto o responder a este correo con sus dudas.');
        app(CrmQuoteAutomationService::class)->process(CrmQuoteAutomationTask::where('kind','reply')->sole()->id);
        foreach (['whatsapp','instagram','facebook','telegram'] as $platform) {
            $source=BrightbeanMessage::create(['workspace_id'=>(string)Str::uuid(),'external_id'=>(string)Str::uuid(),'conversation_id'=>(string)Str::uuid(),
                'contact_id'=>(string)Str::uuid(),'connection_id'=>(string)Str::uuid(),'platform'=>$platform,'direction'=>'in','status'=>'received','internal'=>false,
                'text'=>'Gracias por la información.','body'=>[],'contact'=>['email'=>$this->person->email],'source_created_at'=>now(),'source_updated_at'=>now()]);
            app(CommunicationService::class)->syncBrightbean($source);
        }
        $thread=CommunicationThread::where('channel','email')->sole();
        $response=$this->actingAs($this->seller)->get(route('communications.index',['thread'=>$thread->id]))->assertOk()
            ->assertSee('María Fernández')->assertSee('Respuesta con IA')->assertSee('Instagram')->assertSee('WhatsApp')->assertSee('Facebook')->assertSee('Telegram');
        $this->get(route('communications.index',['nuevo'=>1]))->assertOk()->assertSee('La conversación comienza aquí');
        if ($capture=getenv('SEFAR_COMMS_CAPTURE_DIR')) {
            if (!is_dir($capture)) mkdir($capture,0777,true);
            $local=function ($html) {
                $html=preg_replace('~<script\b[^>]*>.*?</script>~is','',$html);
                return preg_replace_callback('~((?:src|href)=["\'])https?://[^/"\']+/(css|js|vendor|img|images|fonts)/([^"\']*)(["\'])~',
                    fn ($m)=>$m[1].'file:///'.str_replace('\\','/',public_path($m[2].'/'.explode('?',$m[3])[0])).$m[4],$html);
            };
            file_put_contents($capture.'/inbox.html',$local($response->getContent()));
            file_put_contents($capture.'/email.html',$local($this->messages()->last()->getOriginalMessage()->getHtmlBody()));
        }
    }

    public function test_manual_ai_draft_uses_the_selected_quote_snapshot_and_history_without_sending(): void
    {
        $this->account(); $delivery=$this->sent();
        $snapshot=$delivery->snapshot;
        $snapshot['total']='8311.00'; $snapshot['valid_until']='2026-12-31';
        $snapshot['content']['conditions']='Condiciones originales de la versión enviada.';
        $delivery->update(['snapshot'=>$snapshot]);
        $quote=$delivery->quote;
        $quote->profile->update(['revision'=>2]);
        $quote->update(['total'=>9999]);

        $unsubscribe=$this->inbox($delivery,'No quiero recibir más correos.','optout@example.test');
        $unsubscribe->update(['classification'=>'unsubscribe']);
        $thread=$unsubscribe->thread;
        $otherQuote=$this->quote();
        $thread->messages()->create(['source_key'=>hash('sha256','other-quote'),'direction'=>'in','kind'=>'manual','status'=>'received',
            'body'=>'Mensaje de otro presupuesto privado.','recipients'=>[],'quote_id'=>$otherQuote->id]);
        $thread->messages()->create(['source_key'=>hash('sha256','internal-notice'),'direction'=>'out','kind'=>'negative_alert','status'=>'sent',
            'body'=>'Aviso interno privado.','recipients'=>[],'quote_id'=>$quote->id]);
        $thread->messages()->create(['source_key'=>hash('sha256','unsent-message'),'direction'=>'out','kind'=>'manual','status'=>'pending',
            'body'=>'Un mensaje que todavía no fue enviado.','recipients'=>[],'quote_id'=>$quote->id]);
        $selected=$this->inbox($delivery,'Estoy interesado en el presupuesto.','interested@example.test');

        $captured=null;
        Http::fake(function ($request) use (&$captured) {
            $data=$request->data(); $captured=json_decode($data['messages'][1]['content'],true);
            return Http::response(['choices'=>[['message'=>['content'=>json_encode(['body'=>'Gracias por su interés. Nuestro equipo puede aclarar el alcance de la propuesta.'])]]]]);
        });
        $before=CommunicationMessage::count(); $mailCount=$this->messages()->count(); Queue::fake();
        $this->actingAs($this->seller)->postJson(route('communications.draft-ai',$thread),[
            'message_id'=>$selected->id,'instructions'=>'Ofrece una llamada.',
        ])->assertOk()->assertJsonPath('quote_number',$snapshot['number'])->assertJsonPath('version',1)
            ->assertJsonPath('is_current_version',false)->assertJsonPath('has_opt_out',true)
            ->assertJsonPath('body','Gracias por su interés. Nuestro equipo puede aclarar el alcance de la propuesta.');
        $this->assertSame('8311.00',$captured['total']);
        $this->assertSame('2026-12-31',$captured['valid_until']);
        $this->assertSame('Condiciones originales de la versión enviada.',$captured['conditions']);
        $this->assertSame('Ofrece una llamada.',$captured['operator_instructions']);
        $this->assertTrue($captured['quote_state']['prior_unsubscribe']);
        $this->assertFalse($captured['quote_state']['is_current_version']);
        $this->assertArrayNotHasKey('balance',$captured['quote_state']);
        $history=json_encode($captured['conversation'],JSON_UNESCAPED_UNICODE);
        $this->assertStringContainsString('No quiero recibir más correos.',$history);
        $this->assertStringContainsString('Estoy interesado en el presupuesto.',$history);
        $this->assertStringNotContainsString('Mensaje de otro presupuesto privado.',$history);
        $this->assertStringNotContainsString('Aviso interno privado.',$history);
        $this->assertStringNotContainsString('Un mensaje que todavía no fue enviado.',$history);
        $this->assertSame($before,CommunicationMessage::count());
        $this->assertSame($mailCount,$this->messages()->count());
        Queue::assertNotPushed(\App\Jobs\SendCommunication::class,fn ($job)=>CommunicationMessage::find($job->messageId)?->kind==='ai_reply');

        $this->get(route('communications.index',['thread'=>$thread->id,'quote'=>$quote->id]))
            ->assertOk()->assertSee('Redactar con IA')->assertSee('Usar y editar borrador')
            ->assertSee('Solicitud de no recibir correos')->assertSee('data-default-id="'.$selected->id.'"',false);
    }

    public function test_manual_ai_draft_obeys_thread_access_and_rejects_a_message_from_another_thread(): void
    {
        $mine=$this->inbox($this->sent());
        $other=User::factory()->create(['email'=>'other@example.test','owner_id'=>$this->admin->id])->syncRoles('Cliente');
        $foreign=$this->inbox($this->sent($this->quote($other)),'Tengo una consulta.','foreign@example.test');
        Http::fake();
        $this->actingAs($this->seller)->postJson(route('communications.draft-ai',$foreign->thread),['message_id'=>$foreign->id])->assertForbidden();
        $this->postJson(route('communications.draft-ai',$mine->thread),['message_id'=>$foreign->id])->assertUnprocessable();
        $this->actingAs($this->person)->postJson(route('communications.draft-ai',$mine->thread),['message_id'=>$mine->id])->assertForbidden();
        Http::assertNothingSent();
    }

    public function test_manual_ai_draft_includes_current_quote_status_and_balance(): void
    {
        $delivery=$this->sent(); $incoming=$this->inbox($delivery); $captured=null;
        Http::fake(function ($request) use (&$captured) {
            $captured=json_decode($request->data()['messages'][1]['content'],true);
            return Http::response(['choices'=>[['message'=>['content'=>'{"body":"Gracias por su interés."}']]]]);
        });
        $this->actingAs($this->seller)->postJson(route('communications.draft-ai',$incoming->thread),['message_id'=>$incoming->id])
            ->assertOk()->assertJsonPath('is_current_version',true)->assertJsonPath('has_opt_out',false);
        $this->assertSame('sent',$captured['quote_state']['status']);
        $this->assertSame('0.00',$captured['quote_state']['paid']);
        $this->assertSame('2205.00',$captured['quote_state']['balance']);
        $this->assertSame('2026-12-04',$captured['quote_state']['today']);
    }

    public function test_ai_drafts_omit_zero_cents_but_keep_actual_cents(): void
    {
        $incoming=$this->inbox($this->sent());
        Http::fake(['openrouter.ai/*'=>Http::response(['choices'=>[['message'=>['content'=>json_encode([
            'body'=>'Honorarios: 8.311,00 EUR. Abono: 2.493,30 EUR.'
        ])]]]])]);
        $this->actingAs($this->seller)->postJson(route('communications.draft-ai',$incoming->thread),['message_id'=>$incoming->id])
            ->assertOk()->assertJsonPath('body','Honorarios: 8.311 EUR. Abono: 2.493,30 EUR.');
    }

    public function test_manual_ai_draft_does_not_use_a_delivery_from_another_quote(): void
    {
        $incoming=$this->inbox($this->sent()); $otherDelivery=$this->sent($this->quote());
        $incoming->update(['quote_delivery_id'=>$otherDelivery->id]); Http::fake();
        $this->actingAs($this->seller)->postJson(route('communications.draft-ai',$incoming->thread),['message_id'=>$incoming->id])
            ->assertUnprocessable()->assertJsonValidationErrors('message_id');
        Http::assertNothingSent();
    }

    public function test_manual_ai_draft_does_not_guess_when_a_reply_could_match_multiple_versions(): void
    {
        $delivery=$this->sent(); $incoming=$this->inbox($delivery);
        $other=$delivery->replicate();
        $other->forceFill(['revision'=>2,'reservation_key'=>(string)Str::uuid(),'token'=>str_repeat('a',64),
            'token_hash'=>hash('sha256','another-token'),'sent_at'=>now()->subMinute()])->save();
        $incoming->update(['quote_delivery_id'=>null]); Http::fake();
        $response=$this->actingAs($this->seller)->postJson(route('communications.draft-ai',$incoming->thread),['message_id'=>$incoming->id]);
        $response->assertUnprocessable()->assertJsonValidationErrors('message_id')->assertSee('varias versiones');
        Http::assertNothingSent();
    }

    public function test_manual_ai_draft_reports_provider_failure_without_sending_or_exposing_details(): void
    {
        $incoming=$this->inbox($this->sent()); $before=CommunicationMessage::count(); $mailCount=$this->messages()->count();
        Http::fake(['openrouter.ai/*'=>Http::response('private-provider-error',500)]);
        $response=$this->actingAs($this->seller)->postJson(route('communications.draft-ai',$incoming->thread),['message_id'=>$incoming->id]);
        $response->assertStatus(503)->assertJsonPath('message','No se pudo generar el borrador. Revisa la configuración de IA o inténtalo de nuevo.')
            ->assertDontSee('private-provider-error');
        $this->assertSame($before,CommunicationMessage::count()); $this->assertSame($mailCount,$this->messages()->count());
        Queue::assertNotPushed(\App\Jobs\SendCommunication::class,fn ($job)=>CommunicationMessage::find($job->messageId)?->kind==='ai_reply');
    }

    public function test_manual_ai_draft_uses_the_general_prompt_for_a_conversation_without_any_quote(): void
    {
        $this->account();
        $thread=app(CommunicationService::class)->emailThread($this->person);
        $message=$thread->messages()->create(['source_key'=>hash('sha256','unrelated-draft'),'direction'=>'in','kind'=>'manual',
            'status'=>'received','body'=>'Consulta sin presupuesto.','recipients'=>[]]);
        $captured=null;$system=null;$prompt='Atiende la consulta general con claridad y ofrece acompañamiento.';
        \App\Models\Setting::set('communications.prompt_reply',$prompt);
        Http::fake(function ($request) use (&$captured,&$system) {
            $captured=json_decode($request['messages'][1]['content'],true);$system=$request['messages'][0]['content'];
            return Http::response(['choices'=>[['message'=>['content'=>'{"body":"Podemos orientarle con su consulta. ¿Qué información necesita?"}']]]]);
        });
        $before=CommunicationMessage::count();$mailCount=$this->messages()->count();
        $this->actingAs($this->seller)->postJson(route('communications.draft-ai',$thread),['message_id'=>$message->id])
            ->assertOk()->assertJsonPath('quote_number',null)->assertJsonPath('version',null)->assertJsonPath('has_opt_out',false)
            ->assertJsonPath('body','Podemos orientarle con su consulta. ¿Qué información necesita?');
        $this->assertStringStartsWith($prompt,$system);$this->assertSame('Consulta sin presupuesto.',$captured['incoming_message']);
        $this->assertSame([],$captured['sent_quotes']);$this->assertArrayNotHasKey('quote_state',$captured);$this->assertArrayNotHasKey('total',$captured);
        $this->assertSame($before,CommunicationMessage::count());$this->assertSame($mailCount,$this->messages()->count());
        $page=$this->get(route('communications.index',['thread'=>$thread->id]))->assertOk()->assertSee('data-default-id="'.$message->id.'"',false)->assertSee('prompt general de Comunicaciones');
        if ($folder=getenv('SEFAR_GENERAL_PROMPT_DIR')) {
            if (!is_dir($folder)) mkdir($folder,0777,true);
            $local=fn ($html)=>preg_replace_callback('~https?://[^/"\s]+/((?:css|js|vendor|img|fonts)/[^"\s<>]*)~',fn ($m)=>'file:///'.str_replace('\\','/',public_path()).'/'.$m[1],$html);
            file_put_contents($folder.'/general-inbox.html',$local($page->getContent()));
            file_put_contents($folder.'/general-settings.html',$local($this->actingAs($this->admin)->get(route('communications.settings'))->getContent()));
        }
    }

    public function test_one_saved_general_prompt_is_used_by_manual_and_automatic_replies_with_or_without_a_quote(): void
    {
        $this->account();$prompt='PROMPT GENERAL COMPARTIDO: responde las consultas con claridad.';$summary='RESUMEN DE SEGUIMIENTO INDEPENDIENTE';
        \App\Models\Setting::set('communications.prompt_summary',$summary);
        $this->actingAs($this->admin)->put(route('communications.prompts'),['reply_prompt'=>$prompt,'auto_reply_enabled'=>1])->assertSessionHasNoErrors();
        $this->assertSame($summary,\App\Models\Setting::get('communications.prompt_summary'));
        $systems=[];
        Http::fake(function ($request) use (&$systems) {
            $systems[]=$request['messages'][0]['content'];
            return Http::response(['choices'=>[['message'=>['content'=>'{"classification":"help","confidence":99,"body":"Nuestro equipo puede ayudarle con su consulta."}']]]]);
        });
        $general=app(CommunicationInboundEmail::class)->record(['from'=>$this->person->email,'message_id'=>'shared-prompt-general@example.test','body'=>'¿Cómo puedo completar mis datos?']);
        $this->actingAs($this->seller)->postJson(route('communications.draft-ai',$general->thread),['message_id'=>$general->id])->assertOk();
        $task=DB::table('communication_automation_tasks')->where('message_id',$general->id)->first();
        app(\App\Services\CommunicationAutomation::class)->process($task->id);
        $delivery=$this->sent();$quoteReply=$this->inbox($delivery,'¿Pueden aclarar el alcance?','shared-prompt-quote@example.test');
        $this->postJson(route('communications.draft-ai',$quoteReply->thread),['message_id'=>$quoteReply->id])->assertOk()->assertJsonPath('quote_number',$delivery->snapshot['number']);
        $quoteTask=CrmQuoteAutomationTask::where('message_id',$quoteReply->id)->where('kind','reply')->firstOrFail();
        app(CrmQuoteAutomationService::class)->process($quoteTask->id);
        $this->assertCount(4,$systems);
        foreach ($systems as $system) { $this->assertStringStartsWith($prompt,$system);$this->assertStringNotContainsString($summary,$system); }
        $this->assertSame(2,CommunicationMessage::where('kind','ai_reply')->where('status','sent')->count());
        $this->actingAs($this->admin)->get(route('communications.settings'))->assertOk()->assertSee('Prompt general para responder correos')->assertSee($prompt);
    }

    public function test_a_general_draft_includes_sent_quote_context_and_excludes_internal_unsent_future_or_foreign_messages(): void
    {
        $delivery=$this->sent();$thread=app(CommunicationService::class)->emailThread($this->person);
        $thread->messages()->create(['source_key'=>hash('sha256','general-private'),'direction'=>'out','kind'=>'inbound_copy','status'=>'sent','body'=>'Aviso privado al equipo','recipients'=>[]]);
        $thread->messages()->create(['source_key'=>hash('sha256','general-unsent'),'direction'=>'out','kind'=>'manual','status'=>'pending','body'=>'Borrador aún no enviado','recipients'=>[]]);
        $selected=app(CommunicationInboundEmail::class)->record(['from'=>$this->person->email,'message_id'=>'general-context@example.test','subject'=>'Mi próxima gestión','body'=>'¿Qué necesito para avanzar?']);
        $thread->messages()->create(['source_key'=>hash('sha256','general-future'),'direction'=>'in','kind'=>'manual','status'=>'received','body'=>'Mensaje posterior a la selección','recipients'=>[]]);
        $other=User::factory()->create(['name'=>'Otra persona privada','email'=>'foreign@example.test'])->syncRoles('Cliente');$this->sent($this->quote($other));
        $captured=null;
        Http::fake(function ($request) use (&$captured) {
            $captured=json_decode($request['messages'][1]['content'],true);
            return Http::response(['choices'=>[['message'=>['content'=>'{"body":"Podemos revisar el próximo paso de su gestión."}']]]]);
        });
        $this->actingAs($this->seller)->postJson(route('communications.draft-ai',$thread),['message_id'=>$selected->id])->assertOk()->assertJsonPath('quote_number',null);
        $this->assertSame($delivery->snapshot['number'],$captured['sent_quotes'][0]['number']);$this->assertCount(1,$captured['sent_quotes']);
        $this->assertSame('Mi próxima gestión',$captured['incoming_subject']);
        $encoded=json_encode($captured,JSON_UNESCAPED_UNICODE);
        foreach (['Aviso privado al equipo','Borrador aún no enviado','Mensaje posterior a la selección','Otra persona privada'] as $excluded) $this->assertStringNotContainsString($excluded,$encoded);
    }

    public function test_general_drafts_still_reject_automatic_deleted_empty_or_unavailable_incoming_messages(): void
    {
        $thread=app(CommunicationService::class)->emailThread($this->person);Http::fake();$this->actingAs($this->seller);
        foreach ([['classification'=>'automatic','body'=>'Fuera de oficina'],['status'=>'deleted','body'=>'Borrado'],['body'=>''],['body'=>'Adjuntos','headers'=>['content_unavailable'=>true]]] as $i=>$attributes) {
            $message=$thread->messages()->create($attributes+['source_key'=>hash('sha256','invalid-general-'.$i),'direction'=>'in','kind'=>'manual','status'=>'received','recipients'=>[]]);
            $this->postJson(route('communications.draft-ai',$thread),['message_id'=>$message->id])->assertUnprocessable()->assertJsonValidationErrors('message_id');
        }
        Http::assertNothingSent();
    }
}
