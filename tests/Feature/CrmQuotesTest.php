<?php

namespace Tests\Feature;

use App\Http\Middleware\AuditRequests;
use App\Jobs\SendCrmQuoteReceipt;
use App\Models\{AppMailLog, Compras, CrmQuote, CrmQuoteDelivery, CrmQuotePaymentOrder, CrmQuoteTemplate, EmailSuppression, Lead, Servicio, User};
use App\Services\{CrmQuoteCheckout, CrmQuoteDeliveryService, CrmQuotePdf, CrmQuoteStripeGateway, CrmQuoteTemplates};
use Carbon\Carbon;
use Illuminate\Support\Facades\{DB, Http, Mail, Queue, Schema};
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Str;
use App\Models\{CrmQuoteBatch, CrmQuoteBatchRecipient};
use App\Services\{CrmQuoteBatchRecovery, CrmQuoteBatchService, CrmQuoteRecipientImporter, AppMailSesFactory};
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\DataProvider;
use Spatie\Permission\Models\{Permission, Role};
use Tests\TestCase;

class CrmQuotesTest extends TestCase
{
    use \Tests\Concerns\RegistrationSchema;

    private Servicio $service;
    private FakeCrmQuoteStripeGateway $stripe;

    protected function setUp(): void
    {
        parent::setUp();
        config(['database.default'=>'sqlite','database.connections.sqlite.database'=>':memory:',
            'cache.default'=>'array','session.driver'=>'array','mail.default'=>'app-mail','app_mail.original_mailer'=>'array',
            'mail.from.address'=>'app@example.test','services.stripe.key'=>'pk_test_fake','services.stripe.secret'=>'sk_test_fake',
            'services.stripe.quote_webhook_secret'=>'whsec_quote_test','app.key'=>'base64:'.base64_encode(str_repeat('q',32))]);
        DB::purge('sqlite');
        Carbon::setTestNow(Carbon::parse('2026-12-01T15:00:00Z'));
        $this->withoutMiddleware(AuditRequests::class);
        Http::preventStrayRequests(); Queue::fake();
        $this->createRegistrationSchema();
        if (! Schema::hasColumn('users', 'is_superadmin')) {
            Schema::table('users', fn ($table) => $table->boolean('is_superadmin')->default(false));
        }
        Schema::table('servicios',function ($t) { $t->text('descripcion_publica')->nullable(); });
        Schema::table('facturas',function ($t) { $t->string('idcharge')->nullable(); $t->string('idcus')->nullable(); });
        $this->service=Servicio::create(['nombre'=>'Recurso de Alzada','id_hubspot'=>'alzada','precio'=>1200]);
        Servicio::create(['nombre'=>'Auditoría de Expedientes','id_hubspot'=>'audit-pt','precio'=>599]);
        $userColumns=Schema::getColumnListing('users');
        $this->artisan('migrate',['--path'=>[
            'database/migrations/2026_11_23_090000_create_leads_table.php',
            'database/migrations/2026_11_23_110000_create_crm_activities_and_quotes.php',
            'database/migrations/2026_11_27_190000_create_app_mail_logs_table.php',
            'database/migrations/2026_11_27_200000_add_email_suppressions_and_followup_limits.php',
            'database/migrations/2026_12_01_120000_extend_crm_quotes_with_templates_delivery_and_payment.php',
            'database/migrations/2026_12_01_130000_create_crm_quote_batches.php',
            'database/migrations/2026_12_01_140000_allow_installments_for_crm_quotes.php',
            'database/migrations/2026_12_01_150000_add_selection_to_crm_quote_batch_recipients.php',
            'database/migrations/2026_12_01_160000_update_approved_crm_quote_templates.php',
            'database/migrations/2026_12_01_180000_allow_guest_crm_quote_payments.php',
            'database/migrations/2026_12_02_130000_add_soft_deletes_to_crm_quotes.php',
            'database/migrations/2026_12_04_140000_create_communications_and_quote_automations.php',
            'database/migrations/2026_12_14_100000_create_quick_payments_table.php',
            'database/migrations/2026_12_14_110000_add_invoice_details_to_quick_payments.php',
            'database/migrations/2026_12_15_120000_add_external_quote_payments.php',
            'database/migrations/2026_12_15_130000_create_quote_balance_followups.php',
            'database/migrations/2026_12_15_140000_create_quote_email_opt_outs.php',
        ]])->assertExitCode(0);
        $this->assertSame($userColumns,Schema::getColumnListing('users'));
        Role::findOrCreate('Administrador');
        foreach (['administrador','cliente','admin.payments'] as $permission) Permission::findOrCreate($permission);
        Role::findByName('Administrador')->givePermissionTo(['administrador','admin.payments']);
        Role::findByName('Cliente')->givePermissionTo('cliente');
        $this->stripe=new FakeCrmQuoteStripeGateway;
        $this->app->instance(CrmQuoteStripeGateway::class,$this->stripe);
        config(['app_mail.ses'=>['key'=>'fake','secret'=>'fake','region'=>'eu-west-1','from_email'=>'sending@example.test','from_name'=>'Sefar Universal','reply_to'=>'support@example.test']]);
        $this->mock(AppMailSesFactory::class)->shouldReceive('make')->andReturnUsing(fn ()=>app(\Illuminate\Mail\MailManager::class)->mailer('array')->getSymfonyTransport());
        $this->mock(CrmQuotePdf::class,function ($mock) {
            $mock->shouldReceive('render')->andReturn('%PDF-1.4 quote');
            $mock->shouldReceive('receipt')->andReturn('%PDF-1.4 receipt');
        });
    }

    protected function tearDown(): void { Carbon::setTestNow(); parent::tearDown(); }

    private function person(array $attributes=[]): User
    {
        return User::factory()->create($attributes+['email'=>'represented@example.test','pay'=>2,'contrato'=>1]);
    }

    private function admin(): User
    {
        return $this->person(['email'=>'admin@example.test'])->syncRoles('Administrador');
    }

    private function superadmin(): User
    {
        $user = User::factory()->create(['email' => 'superadmin@example.test'])->syncRoles('Administrador');
        $user->forceFill(['is_superadmin' => true])->save();
        return $user;
    }

    private function quote(?User $person=null): CrmQuote
    {
        $person ??= $this->person();
        $quote=CrmQuote::create(['quote_number'=>'COT-TEST-'.CrmQuote::withTrashed()->count(),'client_id'=>$person->id,
            'servicio_id'=>$this->service->id,'title'=>'Estrategia Jurídico Administrativa','currency'=>'EUR',
            'subtotal'=>2205,'tax_amount'=>0,'total'=>2205,'status'=>'draft','valid_until'=>now()->addMonths(3)->toDateString()]);
        $quote->items()->create(['description'=>'Fase I · Recurso de Alzada','quantity'=>1,'unit_price'=>2205,'amount'=>2205,'position'=>0]);
        app(CrmQuoteTemplates::class)->profile($quote);
        return $quote->fresh();
    }

    private function send(CrmQuote $quote): CrmQuoteDelivery
    {
        $this->assertTrue(app(CrmQuoteDeliveryService::class)->send($quote->fresh()));
        return $quote->deliveries()->firstOrFail();
    }

    private function payload(User $person): array
    {
        return ['client_id'=>$person->id,'servicio_id'=>$this->service->id,'title'=>'Propuesta de prueba','currency'=>'EUR','status'=>'draft',
            'tax_percent'=>21,'template_id'=>CrmQuoteTemplate::first()->id,'content'=>config('crm_quotes.strategy'),'followups_enabled'=>1,
            'items'=>[['description'=>'Honorarios Fase I','quantity'=>1,'unit_price'=>2205]]];
    }

    private function succeeded(CrmQuote $quote): array
    {
        $checkout=app(CrmQuoteCheckout::class); $checkout->begin($quote,$quote->client);
        $intent=$this->stripe->intents[$quote->fresh()->paymentOrder->payment_intent_id];
        return array_replace($intent,['status'=>'succeeded','amount_received'=>220500]);
    }

    private function webhook(array $intent,array $event=[])
    {
        $body=json_encode($event+['id'=>'evt_quote','object'=>'event','livemode'=>false,'type'=>'payment_intent.succeeded','data'=>['object'=>$intent]]);
        $timestamp=time(); $signature='t='.$timestamp.',v1='.hash_hmac('sha256',$timestamp.'.'.$body,'whsec_quote_test');
        return $this->call('POST','/api/stripe/quotes/webhook',[],[],[],['CONTENT_TYPE'=>'application/json','HTTP_STRIPE_SIGNATURE'=>$signature],$body);
    }

    public function test_source_template_is_per_service_and_does_not_change_the_catalog_price(): void
    {
        $template=app(CrmQuoteTemplates::class)->forService($this->service);
        $this->assertSame('2205.00',$template['content']['unit_price']);
        $this->assertSame(1200,$this->service->fresh()->precio);
        $other=Servicio::create(['nombre'=>'Servicio portugués','id_hubspot'=>'pt','precio'=>750,'descripcion_publica'=>'Servicio para Portugal']);
        $default=app(CrmQuoteTemplates::class)->forService($other);
        $this->assertNull($default['template_id']); $this->assertSame('Servicio portugués',$default['content']['headline']);
        $this->assertSame('750.00',$default['content']['unit_price']);
    }

    public function test_quote_email_has_a_discreet_opt_out_link_and_public_response_offers_only_interest_or_questions(): void
    {
        $quote=$this->quote(); $delivery=$this->send($quote);
        $message=app(\Illuminate\Mail\MailManager::class)->mailer('array')->getSymfonyTransport()->messages()->last()->getOriginalMessage();
        $url=route('quotes.public.unsubscribe.show',$delivery->token);
        $this->assertStringContainsString('Dejar de recibir estos correos',$message->getHtmlBody());
        $this->assertStringContainsString($url,$message->getHtmlBody());
        $this->assertStringContainsString($url,$message->getTextBody());
        $this->get(route('quotes.public.show',$delivery->token))->assertOk()->assertSee('Me interesa, quiero continuar')->assertSee('Tengo una consulta')
            ->assertDontSee('<option value="rejected">',false)->assertDontSee('<option value="unsubscribed">',false);
    }

    public function test_quote_opt_out_requires_post_and_stops_quote_and_balance_emails_without_sending_a_notice(): void
    {
        $quote=$this->quote(); $delivery=$this->send($quote); $this->abono($quote,'1102.50');
        $before=app(\Illuminate\Mail\MailManager::class)->mailer('array')->getSymfonyTransport()->messages()->count();
        $url=route('quotes.public.unsubscribe.show',$delivery->token);
        $this->get($url)->assertOk()->assertSee('Confirmar baja de estos correos')->assertHeader('Referrer-Policy','no-referrer');
        $this->assertDatabaseCount('crm_quote_email_opt_outs',0);
        $this->post(route('quotes.public.unsubscribe',$delivery->token))->assertOk()->assertSee('Hemos registrado su solicitud');
        $this->post(route('quotes.public.unsubscribe',$delivery->token))->assertOk();
        $this->assertDatabaseCount('crm_quote_email_opt_outs',1);
        $this->assertSame('unsubscribed',$quote->fresh()->profile->stop_reason);
        $this->assertSame('opt_out',$quote->fresh()->balanceFollowup->stop_reason);
        $this->assertDatabaseHas('communication_messages',['quote_id'=>$quote->id,'classification'=>'unsubscribe']);
        $this->assertSame($before,app(\Illuminate\Mail\MailManager::class)->mailer('array')->getSymfonyTransport()->messages()->count());
        $thread=app(\App\Services\CommunicationService::class)->emailThread($quote->client);
        $queued=app(\App\Services\CommunicationService::class)->enqueue($thread,['kind'=>'ai_reply','quote_id'=>$quote->id,
            'body'=>'Respuesta automática','recipients'=>[$delivery->recipient_email]],'queued-before-optout');
        $this->assertSame('cancelled',app(\App\Services\CommunicationService::class)->send($queued));
        $this->assertSame('recipient_opted_out',$queued->fresh()->error_code);
        $other=$this->quote($quote->client);
        try { app(CrmQuoteDeliveryService::class)->send($other); $this->fail('An opted-out address must not receive another quote.'); }
        catch (ValidationException $e) { $this->assertArrayHasKey('send',$e->errors()); }
        Carbon::setTestNow(now()->addDays(31)); $this->artisan('followups:quote-balances')->assertExitCode(0);
        $this->assertSame(0,\App\Models\CommunicationMessage::where('kind','balance_reminder')->count());
    }

    public function test_an_archived_quote_does_not_prevent_a_recipient_from_opting_out(): void
    {
        $quote=$this->quote(); $delivery=$this->send($quote); $quote->delete();
        $this->get(route('quotes.public.unsubscribe.show',$delivery->token))->assertOk();
        $this->post(route('quotes.public.unsubscribe',$delivery->token))->assertOk();
        $this->assertDatabaseHas('crm_quote_email_opt_outs',['email'=>$delivery->recipient_email]);
    }

    public function test_an_existing_unsubscribe_response_blocks_future_quotes_to_the_address(): void
    {
        $quote=$this->quote(); $delivery=$this->send($quote);
        app(CrmQuoteDeliveryService::class)->response($quote,'unsubscribed','No enviar más correos.');
        $this->assertDatabaseHas('crm_quote_email_opt_outs',['email'=>$delivery->recipient_email]);
        $other=$this->quote($quote->client);
        try { app(CrmQuoteDeliveryService::class)->send($other); $this->fail('An opted-out address must not receive another quote.'); }
        catch (ValidationException $e) { $this->assertArrayHasKey('send',$e->errors()); }
    }

    public function test_opt_out_migration_preserves_existing_explicit_requests(): void
    {
        $quote=$this->quote(); $this->send($quote); $quote->profile->update(['response_kind'=>'unsubscribed']);
        Schema::dropIfExists('crm_quote_email_opt_outs');
        (require database_path('migrations/2026_12_15_140000_create_quote_email_opt_outs.php'))->up();
        $this->assertDatabaseHas('crm_quote_email_opt_outs',['email'=>$quote->client->email]);
    }

    public function test_opt_out_migration_preserves_previous_requests_in_conversations(): void
    {
        $quote=$this->quote(); $this->send($quote);
        $thread=app(\App\Services\CommunicationService::class)->emailThread($quote->client);
        foreach (['OLD-REQUEST@example.test',null] as $sender) {
            \App\Models\CommunicationMessage::create(['thread_id'=>$thread->id,'direction'=>'in','kind'=>'quote_response',
                'status'=>'received','source_key'=>(string)Str::uuid(),'body'=>'No enviar más correos','recipients'=>[],
                'sender_email'=>$sender,'classification'=>'unsubscribe']);
        }
        Schema::dropIfExists('crm_quote_email_opt_outs');
        (require database_path('migrations/2026_12_15_140000_create_quote_email_opt_outs.php'))->up();
        $this->assertDatabaseHas('crm_quote_email_opt_outs',['email'=>'old-request@example.test']);
        $this->assertDatabaseHas('crm_quote_email_opt_outs',['email'=>$quote->client->email]);
    }

    public function test_dashboard_counts_quotes_once_and_separates_confirmed_money_by_currency(): void
    {
        $person=$this->person(); $waiting=$this->quote($person); $link=$this->send($waiting);
        $link->update(['opened_at'=>now(),'viewed_at'=>now(),'pdf_downloaded_at'=>now()]);
        $token=bin2hex(random_bytes(32));
        $copy=$link->fresh()->replicate();
        $copy->forceFill(['kind'=>'followup','sequence'=>1,'reservation_key'=>(string)Str::uuid(),'token'=>$token,'token_hash'=>hash('sha256',$token)])->save();
        $waiting->profile()->update(['next_followup_at'=>now()->subHour()]);
        $partial=$this->quote($person); $partial->update(['subtotal'=>3000,'total'=>3000]); $this->send($partial); $this->abono($partial,'1500.00');
        $paid=$this->quote($person); $this->send($paid); $this->abono($paid,'2205.00');
        $dollars=$this->quote($person); $dollars->update(['currency'=>'USD','total'=>1000,'subtotal'=>1000]);
        $before=CrmQuoteDelivery::count();
        $this->actingAs($this->admin());
        $response=$this->get(route('crm.quotes.dashboard'))->assertOk()->assertSee('Seguimiento de presupuestos');
        $dashboard=$response->viewData('dashboard');
        foreach (['total'=>4,'sent'=>3,'viewed'=>1,'opened'=>1,'downloaded'=>1,'with_payments'=>2,'due'=>1,'attention'=>1] as $key=>$value) {
            $this->assertSame($value,$dashboard['stats'][$key],$key);
        }
        $eur=$dashboard['money']->firstWhere('currency','EUR'); $usd=$dashboard['money']->firstWhere('currency','USD');
        $this->assertSame(7410.0,(float)$eur->quoted); $this->assertSame(3705.0,(float)$eur->collected); $this->assertSame(3705.0,(float)$eur->balance);
        $this->assertSame(1000.0,(float)$usd->quoted); $this->assertSame(0.0,(float)$usd->collected); $this->assertSame(0.0,(float)$usd->balance);
        $this->assertSame([$waiting->id],$dashboard['upcoming']->modelKeys());
        $this->assertNotNull($dashboard['quotes']->getCollection()->firstWhere('id',$waiting->id)->last_viewed_at);
        $focused=$this->get(route('crm.quotes.dashboard',['focus'=>'attention']))->assertOk()->viewData('dashboard');
        $this->assertSame([$waiting->id],$focused['quotes']->getCollection()->modelKeys());
        $filtered=$this->get(route('crm.quotes.dashboard',['currency'=>'USD']))->assertOk()->viewData('dashboard');
        $this->assertSame(1,$filtered['stats']['total']); $this->assertSame(['USD'],$filtered['money']->pluck('currency')->all());
        $this->assertSame($before,CrmQuoteDelivery::count()); $this->assertDatabaseCount('compras',2);
    }

    public function test_dashboard_uses_current_revision_and_displays_mail_and_payment_incidents(): void
    {
        $quote=$this->quote(); $link=$this->send($quote); $link->update(['opened_at'=>now(),'viewed_at'=>now(),'status'=>'uncertain']);
        $quote->profile()->update(['revision'=>2]);
        $token=bin2hex(random_bytes(32)); $new=$link->fresh()->replicate();
        $new->forceFill(['revision'=>2,'reservation_key'=>(string)Str::uuid(),'token'=>$token,'token_hash'=>hash('sha256',$token),
            'status'=>'sent','opened_at'=>null,'viewed_at'=>null,'app_mail_log_id'=>null])->save();
        $this->actingAs($this->admin());
        $dashboard=$this->get(route('crm.quotes.dashboard'))->assertOk()->viewData('dashboard');
        $this->assertSame(1,$dashboard['stats']['sent']); $this->assertSame(0,$dashboard['stats']['viewed']);
        $this->assertSame(0,$dashboard['stats']['mail_issues']);
        $new->update(['status'=>'uncertain']);
        $dashboard=$this->get(route('crm.quotes.dashboard',['focus'=>'mail_issue']))->assertOk()->assertSee('Envío por revisar')->viewData('dashboard');
        $this->assertSame(1,$dashboard['stats']['mail_issues']); $this->assertSame(1,$dashboard['quotes']->total());
        $quote->paymentOrders()->create(['uuid'=>(string)Str::uuid(),'user_id'=>$quote->client_id,'revision'=>2,'sequence'=>1,
            'amount'=>441,'currency'=>'EUR','status'=>'uncertain','stripe_mode'=>'test','snapshot'=>$link->snapshot]);
        $dashboard=$this->get(route('crm.quotes.dashboard',['focus'=>'payment_issue']))->assertOk()->assertSee('Pago por comprobar')->viewData('dashboard');
        $this->assertSame(1,$dashboard['stats']['payment_issues']);
        $this->assertSame(0.0,(float)$dashboard['money']->first()->collected);
    }

    public function test_dashboard_date_filters_use_caracas_and_internal_access_remains_restricted(): void
    {
        $person=$this->person(); $inside=$this->quote($person); $outside=$this->quote($person);
        $inside->forceFill(['created_at'=>Carbon::parse('2026-12-01T00:30:00-04:00')->timezone(config('app.timezone'))])->save();
        $outside->forceFill(['created_at'=>Carbon::parse('2026-11-30T23:30:00-04:00')->timezone(config('app.timezone'))])->save();
        $this->get(route('crm.quotes.dashboard'))->assertRedirect(route('login'));
        $this->actingAs($person)->get(route('crm.quotes.dashboard'))->assertForbidden();
        $this->actingAs($this->admin());
        $dashboard=$this->get(route('crm.quotes.dashboard',['from'=>'2026-12-01','to'=>'2026-12-01']))->assertOk()->viewData('dashboard');
        $this->assertSame(1,$dashboard['stats']['total']);
        $this->assertSame([$inside->id],$dashboard['quotes']->getCollection()->modelKeys());
        $this->get(route('crm.quotes.dashboard',['from'=>'2026-12-02','to'=>'2026-12-01']))->assertSessionHasErrors('to');
        $empty=$this->get(route('crm.quotes.dashboard',['from'=>'2027-01-01']))->assertOk()->viewData('dashboard');
        $this->assertSame(0,$empty['stats']['total']); $this->assertCount(0,$empty['money']);
    }

    public function test_admin_can_create_review_edit_templates_and_send_a_quote(): void
    {
        $person=$this->person(); $this->actingAs($this->admin());
        $this->get(route('crm.quotes.create'))->assertOk()->assertSee('Servicio presupuestado');
        $this->post(route('crm.quotes.store'),$this->payload($person))->assertRedirect();
        $quote=CrmQuote::firstOrFail();
        $this->assertSame('2668.05',$quote->total); $this->assertSame('draft',$quote->status);
        $this->get(route('crm.quotes.show',$quote))->assertOk()->assertSee('Pagar ahora');
        $this->get(route('crm.quotes.edit',$quote))->assertOk()->assertSee('Estrategia Jurídico Administrativa');
        $this->get(route('crm.quotes.index'))->assertOk()->assertSee($quote->quote_number);
        $template=CrmQuoteTemplate::first();
        $this->get(route('crm.quote-templates.index'))->assertOk();
        $this->get(route('crm.quote-templates.edit',$template))->assertOk();
        $content=$template->content; $content['introduction']='Texto actualizado para futuros presupuestos.';
        $this->put(route('crm.quote-templates.update',$template),['name'=>'Plantilla revisada','servicio_id'=>$this->service->id,'content'=>$content])->assertRedirect();
        $this->assertSame(3,$template->fresh()->revision);
        $this->assertNotSame($content['introduction'],$quote->fresh()->profile->content['introduction']);
        $this->post(route('crm.quotes.send',$quote))->assertRedirect()->assertSessionHas('success');
        $this->assertSame('sent',$quote->fresh()->status);
    }

    public function test_initial_email_uses_app_mail_has_pdf_payment_and_private_tracking(): void
    {
        $quote=$this->quote(); $delivery=$this->send($quote);
        $this->assertDatabaseCount('app_mail_logs',1); $this->assertSame(AppMailLog::sole()->id,$delivery->app_mail_log_id);
        $message=app(\Illuminate\Mail\MailManager::class)->mailer('array')->getSymfonyTransport()->messages()->sole()->getOriginalMessage();
        $html=$message->getHtmlBody();
        $this->assertStringContainsString('data-sefar-email-template="base-v1"',$html);
        $this->assertStringContainsString('Pagar ahora',$html); $this->assertStringContainsString(route('quotes.public.pay',$delivery->token),$html);
        $this->assertCount(1,array_filter($message->getAttachments(),fn ($part)=>$part->getDisposition()==='attachment'));
        $this->assertCount(2,array_filter($message->getAttachments(),fn ($part)=>$part->getDisposition()==='inline'));
        $this->assertStringContainsString('cid:',$html);
        $this->assertStringContainsString('Fase I. Defensa administrativa',$html);
        $this->assertStringContainsString('Fase II. Defensa contencioso-administrativa',$html);
        $this->assertStringContainsString('Transcurrido el plazo legal',$message->getTextBody());
        foreach ($message->getAttachments() as $part) {
            if ($part->getDisposition()==='inline') $this->assertStringContainsString('cid:'.$part->getContentId(),$html);
        }
        $this->assertNotSame($delivery->token,DB::table('crm_quote_deliveries')->value('token'));
        $this->assertArrayNotHasKey('token',$delivery->toArray());
        $this->assertNotNull($quote->fresh()->profile->next_followup_at);
        $this->post(route('quotes.public.response',$delivery->token),['kind'=>'interested'])->assertRedirect(route('quotes.public.show',$delivery->token));
        $this->assertSame('interested',$quote->fresh()->profile->stop_reason);
    }

    public function test_only_superadmins_can_soft_delete_quotes_and_public_links_stop_working(): void
    {
        $quote = $this->quote();
        $delivery = $this->send($quote);

        $this->actingAs($this->admin())->get(route('crm.quotes.show', $quote))
            ->assertOk()->assertDontSee('Eliminar presupuesto');
        $this->delete(route('crm.quotes.destroy', $quote))->assertForbidden();
        $this->assertNull($quote->fresh()->deleted_at);

        $superadmin = $this->superadmin();
        $this->actingAs($superadmin)->get(route('crm.quotes.show', $quote))
            ->assertOk()->assertSee('Eliminar presupuesto');
        $this->delete(route('crm.quotes.destroy', $quote))->assertRedirect(route('crm.quotes.index'));

        $deleted = CrmQuote::withTrashed()->findOrFail($quote->id);
        $this->assertNotNull($deleted->deleted_at);
        $this->assertSame($superadmin->id, $deleted->deleted_by);
        $this->assertDatabaseHas('crm_quote_items', ['crm_quote_id' => $quote->id]);
        $this->assertDatabaseHas('crm_quote_deliveries', ['id' => $delivery->id, 'crm_quote_id' => $quote->id]);
        $this->assertDatabaseHas('crm_quote_profiles', ['crm_quote_id' => $quote->id, 'followups_enabled' => 0]);
        $this->get(route('quotes.public.show', $delivery->token))->assertNotFound();
        Http::assertNothingSent();
    }

    public function test_quotes_with_payment_history_or_active_delivery_cannot_be_deleted(): void
    {
        $superadmin = $this->superadmin();
        $quote = $this->quote();
        $quote->paymentOrders()->create([
            'uuid' => (string) Str::uuid(), 'user_id' => $quote->client_id, 'revision' => 1,
            'amount' => 2205, 'currency' => 'EUR', 'status' => 'failed',
            'snapshot' => ['title' => $quote->title], 'stripe_mode' => 'test',
        ]);

        $this->actingAs($superadmin)->delete(route('crm.quotes.destroy', $quote))->assertConflict();
        $this->assertNull($quote->fresh()->deleted_at);

        $other = $this->quote($this->person(['email' => 'other-represented@example.test']));
        $delivery = $this->send($other);
        $delivery->update(['status' => 'reserved']);
        $this->delete(route('crm.quotes.destroy', $other))->assertConflict();
        $this->assertNull($other->fresh()->deleted_at);
    }

    public function test_quote_with_retryable_active_batch_row_cannot_be_deleted(): void
    {
        $superadmin = $this->superadmin();
        $quote = $this->quote();
        $batch = CrmQuoteBatch::create([
            'uuid' => (string) Str::uuid(), 'name' => 'Lote en curso', 'created_by' => $superadmin->id,
            'servicio_id' => $quote->servicio_id, 'prototype' => ['title' => 'Prueba'], 'status' => 'sending',
        ]);
        CrmQuoteBatchRecipient::create([
            'batch_id' => $batch->id, 'row_number' => 1, 'email' => $quote->client->email,
            'status' => 'processing', 'crm_quote_id' => $quote->id,
        ]);

        $this->actingAs($superadmin)->delete(route('crm.quotes.destroy', $quote))->assertConflict();
        $this->assertNull($quote->fresh()->deleted_at);
    }

    public function test_no_duplicate_initial_send_and_a_revision_keeps_the_old_snapshot(): void
    {
        $quote=$this->quote(); $first=$this->send($quote);
        try { app(CrmQuoteDeliveryService::class)->send($quote->fresh()); $this->fail('Duplicate initial delivery'); }
        catch(ValidationException) { $this->assertDatabaseCount('crm_quote_deliveries',1); }
        $this->actingAs($this->admin()); $payload=$this->payload($quote->client); $payload['content']['headline']='Nueva propuesta';
        $this->put(route('crm.quotes.update',$quote),$payload)->assertRedirect();
        $this->assertSame('draft',$quote->fresh()->status); $this->assertSame(2,$quote->fresh()->profile->revision);
        $this->assertSame('Estrategia Jurídico-Administrativa',$first->fresh()->snapshot['content']['headline']);
        $this->actingAs($quote->client)->get(route('quotes.public.pay',$first->token))->assertConflict();
        $this->assertNull($first->fresh()->viewed_at);
        $this->postJson(route('quotes.client.intent',$quote))->assertUnprocessable();
        $this->send($quote->fresh()); $this->assertDatabaseCount('crm_quote_deliveries',2);
    }

    public function test_tracking_distinguishes_pixel_page_and_head_without_asserting_a_read(): void
    {
        $delivery=$this->send($this->quote());
        $this->call('HEAD',route('quotes.public.show',$delivery->token))->assertOk();
        $this->assertNull($delivery->fresh()->viewed_at);
        $this->get(route('quotes.public.open',$delivery->token))->assertOk()->assertHeader('Content-Type','image/gif');
        $this->assertNotNull($delivery->fresh()->opened_at); $this->assertNull($delivery->fresh()->viewed_at);
        $this->get(route('quotes.public.show',$delivery->token))->assertOk()->assertHeader('Referrer-Policy','no-referrer')->assertSee('Pagar ahora');
        $this->assertNotNull($delivery->fresh()->viewed_at);
        $this->get(route('quotes.public.pdf',$delivery->token))->assertOk()->assertHeader('Content-Type','application/pdf');
        $this->assertNotNull($delivery->fresh()->pdf_downloaded_at);
        $this->get('/presupuesto/'.str_repeat('0',64))->assertNotFound();
        $this->get('/presupuesto/not-a-token')->assertNotFound();
    }

    public function test_exactly_three_reminders_are_spaced_fifteen_days_and_dry_run_is_read_only(): void
    {
        $quote=$this->quote(); $this->send($quote);
        Carbon::setTestNow(now()->addDays(14)); $this->artisan('followups:crm-quotes')->assertExitCode(0);
        $this->assertDatabaseCount('crm_quote_deliveries',1);
        Carbon::setTestNow(now()->addDay()); $this->artisan('followups:crm-quotes',['--dry-run'=>true])->assertExitCode(0);
        $this->assertDatabaseCount('crm_quote_deliveries',1);
        for ($count=1;$count<=3;$count++) {
            $this->artisan('followups:crm-quotes')->assertExitCode(0);
            $this->assertSame($count,$quote->fresh()->profile->followup_count);
            $this->artisan('followups:crm-quotes')->assertExitCode(0);
            $this->assertDatabaseCount('crm_quote_deliveries',$count+1);
            Carbon::setTestNow(now()->addDays(15));
        }
        $this->artisan('followups:crm-quotes')->assertExitCode(0);
        $this->assertDatabaseCount('crm_quote_deliveries',4); $this->assertSame('limit_reached',$quote->fresh()->profile->stop_reason);
    }

    #[DataProvider('stopReasons')]
    public function test_reminders_stop_after_response_rejection_expiry_or_bounce(string $reason): void
    {
        $quote=$this->quote(); $this->send($quote);
        if ($reason==='bounce') EmailSuppression::create(['email'=>$quote->client->email,'reason'=>'hard_bounce','blocked_at'=>now()]);
        elseif ($reason==='expired') $quote->update(['valid_until'=>now()->subDay()->toDateString()]);
        elseif ($reason==='accepted') $quote->update(['status'=>'accepted']);
        else app(CrmQuoteDeliveryService::class)->response($quote,$reason,'Respuesta del representado');
        Carbon::setTestNow(now()->addDays(16)); $this->artisan('followups:crm-quotes')->assertExitCode(0);
        $this->assertDatabaseCount('crm_quote_deliveries',1);
    }
    public static function stopReasons(): array { return [['interested'],['question'],['unsubscribed'],['rejected'],['accepted'],['expired'],['bounce']]; }

    public function test_uncertain_send_is_not_automatically_or_manually_duplicated(): void
    {
        $quote=$this->quote(); Mail::shouldReceive('to')->once()->andThrow(new \RuntimeException('Timeout'));
        $service=app(CrmQuoteDeliveryService::class);
        $this->assertFalse($service->send($quote)); $this->assertFalse($service->send($quote->fresh()));
        $this->assertSame('uncertain',$quote->deliveries()->first()->status);
        $this->assertSame('delivery_unconfirmed',$quote->fresh()->profile->stop_reason);
    }

    public function test_owner_pays_server_amount_in_a_modal_and_reuses_the_same_intent(): void
    {
        $quote=$this->quote(); $this->send($quote); $person=$quote->client;
        $page=$this->actingAs($person)->get(route('quotes.client.show',$quote))->assertOk()->assertSee('quote-payment-modal')->assertSee('Pagar ahora');
        $page->assertSeeInOrder(['Estatus de mi expediente','Mis presupuestos']);
        $this->get(route('quotes.client.index'))->assertOk()->assertSee($quote->quote_number);
        $this->postJson(route('quotes.client.intent',$quote),['amount'=>1,'currency'=>'USD'])->assertOk()->assertJsonPath('paid',false);
        $this->postJson(route('quotes.client.intent',$quote))->assertOk();
        $this->assertCount(1,$this->stripe->creates); $this->assertSame(220500,$this->stripe->creates[0]['payload']['amount']);
        $this->assertSame('eur',$this->stripe->creates[0]['payload']['currency']);
        $this->assertDatabaseCount('compras',0);
        $this->assertSame(2,(int)$person->fresh()->pay);
        $this->actingAs($this->admin())->put(route('crm.quotes.update',$quote),$this->payload($person))->assertConflict();
    }

    public function test_another_account_cannot_open_pay_verify_or_download_receipts(): void
    {
        $quote=$this->quote(); $this->send($quote);
        $this->actingAs($this->person(['email'=>'other@example.test']));
        $this->get(route('quotes.client.show',$quote))->assertNotFound();
        $this->postJson(route('quotes.client.intent',$quote))->assertNotFound();
        $this->get(route('quotes.client.complete',$quote))->assertNotFound();
        $this->get(route('quotes.client.receipt',$quote))->assertNotFound();
        $this->get(route('quotes.client.index'))->assertOk()->assertDontSee($quote->quote_number);
        $this->get(route('crm.quotes.show',$quote))->assertForbidden();
        $this->assertSame([],$this->stripe->creates);
    }

    public function test_personal_payment_link_needs_no_login_and_private_api_remains_protected(): void
    {
        $quote=$this->quote(); $delivery=$this->send($quote);
        $payUrl = route('quotes.public.pay', $delivery->token);
        $this->call('HEAD', $payUrl)->assertOk();
        $this->assertNull($delivery->fresh()->viewed_at);

        $this->get($payUrl)->assertOk()->assertSee('Pagar ahora')
            ->assertSee(route('quotes.public.intent',$delivery->token),false)->assertDontSee(route('login'),false)
            ->assertHeader('Referrer-Policy','no-referrer');
        $viewedAt = now()->toDateTimeString();
        $this->assertSame($viewedAt, $delivery->fresh()->viewed_at?->toDateTimeString());

        $this->travel(1)->minutes();
        $this->get(route('quotes.public.show', $delivery->token))->assertOk();
        $this->get($payUrl)->assertOk();
        $this->assertSame($viewedAt, $delivery->fresh()->viewed_at?->toDateTimeString());
        $this->assertSame([], $this->stripe->creates);
        $this->assertGuest();
        $this->postJson(route('quotes.client.intent',$quote))->assertUnauthorized();
        $this->getJson(route('quotes.client.receipt',$quote))->assertUnauthorized();
    }

    public function test_personal_link_pays_its_registered_recipient_without_login_or_browser_identity(): void
    {
        $quote=$this->quote(); $delivery=$this->send($quote); $count=User::count();
        $this->postJson(route('quotes.public.intent',$delivery->token),['amount'=>1,'currency'=>'USD','user_id'=>999,'quote_id'=>999,'email'=>'other@example.test'])->assertOk();
        $order=$quote->fresh()->activePaymentOrder;
        $this->assertSame((int)$quote->client_id,(int)$order->user_id);
        $this->assertSame(220500,$this->stripe->creates[0]['payload']['amount']);
        $this->assertSame((string)$quote->client_id,$this->stripe->creates[0]['payload']['metadata']['user_id']);
        $this->stripe->intents[$order->payment_intent_id]['status']='succeeded';
        $this->stripe->intents[$order->payment_intent_id]['amount_received']=220500;
        $this->getJson(route('quotes.public.complete',['token'=>$delivery->token,'payment_reference'=>$order->uuid]))->assertOk()->assertJsonPath('paid',true);
        $this->get(route('quotes.public.receipt',$delivery->token))->assertOk()->assertHeader('Content-Type','application/pdf');
        $this->get(route('quotes.public.pay',$delivery->token))->assertOk()->assertSee('Pago confirmado');
        $this->assertDatabaseCount('facturas',1); $this->assertDatabaseCount('compras',1);
        $this->assertDatabaseCount('users',$count); $this->assertGuest();
    }

    public function test_a_lead_can_pay_abonos_and_receive_receipts_without_creating_an_account(): void
    {
        $quote=$this->quote(); $lead=Lead::create(['nombre'=>'Ana Sin Cuenta','email'=>'lead@example.test']);
        $quote->update(['client_id'=>null,'lead_id'=>$lead->id]); $delivery=$this->send($quote); $count=User::count();
        $key=(string)Str::uuid();
        $selection=['payment_option'=>'installment','installment_amount'=>'1200.00','payment_key'=>$key];
        $this->postJson(route('quotes.public.intent',$delivery->token),$selection)->assertOk();
        $first=$quote->fresh()->activePaymentOrder; $this->assertNull($first->user_id);
        $intent=$this->stripe->intents[$first->payment_intent_id]; $intent['status']='succeeded'; $intent['amount_received']=120000;
        unset($intent['metadata']['user_id']);
        $this->stripe->intents[$first->payment_intent_id]=$intent;
        $this->webhook($intent)->assertOk(); $this->webhook($intent)->assertOk();
        $this->getJson(route('quotes.public.complete',['token'=>$delivery->token,'payment_reference'=>$first->uuid]))->assertOk()
            ->assertJsonPath('payment_confirmed',true)->assertJsonPath('balance','1005.00');
        $this->postJson(route('quotes.public.intent',$delivery->token),$selection)->assertOk()->assertJsonPath('payment_confirmed',true);
        $this->assertCount(1,$this->stripe->creates); $this->assertNull(DB::table('facturas')->value('id_cliente'));
        $this->get(route('quotes.public.receipt',['token'=>$delivery->token,'payment'=>$first->id]))->assertOk();
        (new SendCrmQuoteReceipt($first->id))->handle();
        $email=app(\Illuminate\Mail\MailManager::class)->mailer('array')->getSymfonyTransport()->messages()->last()->getOriginalMessage();
        $this->assertSame('lead@example.test',$email->getTo()[0]->getAddress());
        $this->assertStringContainsString('Ana Sin Cuenta',$email->getHtmlBody());
        $this->assertStringContainsString(route('quotes.public.pay',$delivery->token),$email->getHtmlBody());
        $this->postJson(route('quotes.public.intent',$delivery->token),['payment_option'=>'full','payment_key'=>(string)Str::uuid()])->assertOk();
        $last=$quote->fresh()->activePaymentOrder; $this->assertSame('1005.00',$last->amount);
        $this->stripe->intents[$last->payment_intent_id]['status']='succeeded'; $this->stripe->intents[$last->payment_intent_id]['amount_received']=100500;
        $this->getJson(route('quotes.public.complete',['token'=>$delivery->token,'payment_reference'=>$last->uuid]))->assertOk()->assertJsonPath('paid',true);
        $this->assertSame('paid',$quote->fresh()->status); $this->assertDatabaseCount('facturas',2); $this->assertDatabaseCount('compras',2);
        $this->assertDatabaseCount('users',$count); $this->assertGuest();
    }

    public function test_guest_payment_and_receipt_references_cannot_cross_quotes_or_reuse_old_versions(): void
    {
        $person=$this->person(); $one=$this->quote($person); $two=$this->quote($person);
        $link=$this->send($one); $other=$this->send($two); $payment=$this->abono($one,'1102.50');
        $this->getJson(route('quotes.public.complete',['token'=>$other->token,'payment_reference'=>$payment->uuid]))->assertNotFound();
        $this->get(route('quotes.public.receipt',['token'=>$other->token,'payment'=>$payment->id]))->assertNotFound();
        foreach (['intent'=>'postJson','cancel-payment'=>'postJson','complete'=>'getJson','receipt'=>'get'] as $route=>$method) {
            $this->$method(route('quotes.public.'.$route,str_repeat('0',64)))->assertNotFound();
        }
        $two->profile()->increment('revision');
        $this->postJson(route('quotes.public.intent',$other->token))->assertConflict();
        $this->get(route('quotes.public.pay',$other->token))->assertConflict();
        $this->assertCount(1,$this->stripe->creates);
    }

    public function test_guest_payment_can_change_an_unpaid_amount_and_also_work_in_another_logged_in_session(): void
    {
        $quote=$this->quote(); $delivery=$this->send($quote);
        $this->actingAs($this->person(['email'=>'other-session@example.test']));
        $this->postJson(route('quotes.public.intent',$delivery->token),['payment_option'=>'installment','installment_amount'=>'1102.50','payment_key'=>(string)Str::uuid()])->assertOk();
        $order=$quote->fresh()->activePaymentOrder;
        $this->postJson(route('quotes.public.cancel-payment',$delivery->token))->assertOk()->assertJsonPath('payment_status','canceled');
        $this->postJson(route('quotes.public.intent',$delivery->token),['payment_option'=>'installment','installment_amount'=>'1200.00','payment_key'=>(string)Str::uuid()])->assertOk();
        $this->assertSame('canceled',$order->fresh()->status); $this->assertSame('1200.00',$quote->fresh()->activePaymentOrder->amount);
        $this->assertSame((int)$quote->client_id,(int)$quote->fresh()->activePaymentOrder->user_id);
        $this->assertDatabaseCount('compras',0);
    }

    public function test_quote_email_preview_does_not_send_or_track_and_custom_formatting_escapes_personal_data(): void
    {
        $quote=$this->quote(); $quote->client->update(['name'=>'Ana <img src=x onerror=alert(1)> **nombre**']);
        $content=$quote->profile->content;
        $content['email_body']="Respetado/a {{nombre}},\n\n## Su propuesta\n\n**Importante:** *texto editable*.\n\n- Primer beneficio\n- Segundo beneficio";
        $quote->profile->update(['content'=>$content]);
        $this->actingAs($this->admin());
        $response=$this->get(route('crm.quotes.email-preview',$quote))->assertOk();
        $html=$response->getContent();
        $document=new \DOMDocument; @$document->loadHTML('<?xml encoding="UTF-8">'.$html); $xpath=new \DOMXPath($document);
        $this->assertSame(1,$xpath->query('//strong[text()="Importante:"]')->length);
        $this->assertSame(1,$xpath->query('//em[text()="texto editable"]')->length);
        $this->assertSame(0,$xpath->query('//img[@onerror]')->length);
        $this->assertTrue(str_contains($html,'data:image/'));
        $this->assertFalse(str_contains($html,'/apertura.gif'));
        $this->assertTrue(str_contains($html,'&lt;img src=x'));
        $this->assertTrue(str_contains($html,'**nombre**'));
        $this->assertDatabaseCount('crm_quote_deliveries',0); $this->assertDatabaseCount('app_mail_logs',0);
        $this->assertSame([],$this->stripe->creates);
        $this->actingAs($quote->client)->get(route('crm.quotes.email-preview',$quote))->assertForbidden();
    }

    public function test_reading_a_quote_does_not_consume_its_payment_limit_and_retries_do_not_create_more_charges(): void
    {
        $quote=$this->quote(); $delivery=$this->send($quote);
        for ($i=0;$i<3;$i++) $this->get(route('quotes.public.pay',$delivery->token))->assertOk();
        for ($i=0;$i<6;$i++) $this->postJson(route('quotes.public.intent',$delivery->token))->assertOk();
        $this->postJson(route('quotes.public.intent',$delivery->token))->assertStatus(429);
        $this->assertCount(1,$this->stripe->creates); $this->assertDatabaseCount('crm_quote_payment_orders',1);
    }

    public function test_a_personal_link_cannot_charge_a_rejected_or_expired_quote(): void
    {
        $person=$this->person();
        foreach (['rejected','expired','date'] as $reason) {
            $quote=$this->quote($person); $delivery=$this->send($quote);
            $quote->update($reason==='date'?['valid_until'=>now()->subDay()]:['status'=>$reason]);
            $this->postJson(route('quotes.public.intent',$delivery->token))->assertUnprocessable();
        }
        $this->assertDatabaseCount('crm_quote_payment_orders',0); $this->assertSame([],$this->stripe->creates);
    }

    public function test_guest_payment_migration_cannot_roll_back_when_an_accountless_payment_exists(): void
    {
        $quote=$this->quote(); $lead=Lead::create(['nombre'=>'Persona sin cuenta','email'=>'rollback@example.test']);
        $quote->update(['client_id'=>null,'lead_id'=>$lead->id]); $delivery=$this->send($quote);
        $this->postJson(route('quotes.public.intent',$delivery->token))->assertOk();
        try {
            (require database_path('migrations/2026_12_01_180000_allow_guest_crm_quote_payments.php'))->down();
            $this->fail('A guest payment must preserve support for accountless documents.');
        } catch (\RuntimeException $exception) {
            $this->assertStringContainsString('sin cuenta',$exception->getMessage());
        }
        foreach (['crm_quote_payment_orders'=>'user_id','facturas'=>'id_cliente','compras'=>'id_user'] as $table=>$column) {
            $this->assertTrue((bool)collect(Schema::getColumns($table))->firstWhere('name',$column)['nullable']);
        }
    }

    public function test_a_lead_quote_requires_the_same_verified_email_and_is_listed_in_that_account(): void
    {
        $person=$this->person(['email_verified_at'=>null]); $quote=$this->quote($person);
        $lead=Lead::create(['nombre'=>'Persona interesada','email'=>$person->email]); $quote->update(['client_id'=>null,'lead_id'=>$lead->id]);
        $this->send($quote); $this->actingAs($person)->get(route('quotes.client.show',$quote))->assertForbidden();
        $person->forceFill(['email_verified_at'=>now()])->save(); $this->actingAs($person->fresh());
        $this->get(route('quotes.client.show',$quote))->assertOk();
        $this->get(route('quotes.client.index'))->assertOk()->assertSee($quote->quote_number);
    }

    public function test_confirmed_payment_creates_exactly_one_app_receipt_and_stops_followups(): void
    {
        $quote=$this->quote(); $this->send($quote); $intent=$this->succeeded($quote);
        $checkout=app(CrmQuoteCheckout::class);
        $checkout->confirm($quote->fresh()->paymentOrder,$intent); $checkout->confirm($quote->fresh()->paymentOrder,$intent);
        $this->webhook($intent)->assertOk();
        $this->assertSame('paid',$quote->fresh()->status); $this->assertSame('paid',$quote->fresh()->profile->stop_reason);
        $this->assertDatabaseCount('compras',1); $this->assertDatabaseCount('facturas',1);
        $this->assertSame('crm_quote',Compras::sole()->source); $this->assertSame(2205.0,Compras::sole()->monto);
        $this->assertSame(2,(int)$quote->client->fresh()->pay); $this->assertDatabaseCount('registration_meeting_webhooks',0);
        Queue::assertPushed(SendCrmQuoteReceipt::class,1);
        $this->actingAs($quote->client)->get(route('quotes.client.receipt',$quote))->assertOk()->assertHeader('Content-Type','application/pdf');
        $this->get(route('quotes.client.show',$quote))->assertSee('Pago confirmado')->assertDontSee('id="quote-pay-now"',false);
        Carbon::setTestNow(now()->addDays(16)); $this->artisan('followups:crm-quotes')->assertExitCode(0);
        $this->assertDatabaseCount('crm_quote_deliveries',1);
    }

    public function test_receipt_is_mailed_once_using_the_app_mailer(): void
    {
        $quote=$this->quote(); $this->send($quote); $intent=$this->succeeded($quote);
        app(CrmQuoteCheckout::class)->confirm($quote->fresh()->paymentOrder,$intent);
        $job=new SendCrmQuoteReceipt($quote->fresh()->paymentOrder->id); $job->handle(); $job->handle();
        $this->assertSame('sent',$quote->fresh()->paymentOrder->receipt_status); $this->assertDatabaseCount('app_mail_logs',2);
        $messages=app(\Illuminate\Mail\MailManager::class)->mailer('array')->getSymfonyTransport()->messages();
        $this->assertCount(1,$messages->last()->getOriginalMessage()->getAttachments());
        $this->assertStringContainsString('Comprobante de pago',$messages->last()->getOriginalMessage()->getSubject());
    }

    #[DataProvider('invalidPayments')]
    public function test_mismatched_payments_cannot_credit_a_quote(string $field,mixed $value): void
    {
        $quote=$this->quote(); $this->send($quote); $intent=$this->succeeded($quote); data_set($intent,$field,$value);
        try { app(CrmQuoteCheckout::class)->confirm($quote->fresh()->paymentOrder,$intent); $this->fail('Invalid payment credited'); }
        catch(ValidationException) { $this->assertDatabaseCount('compras',0); $this->assertSame('sent',$quote->fresh()->status); }
    }
    public static function invalidPayments(): array
    {
        return [['amount',1],['amount_received',1],['currency','usd'],['id','pi_unrelated'],['metadata.user_id','999'],['metadata.sefar_flow','registration'],['livemode',true]];
    }

    public function test_webhook_requires_a_signature_and_the_primary_account_and_mode(): void
    {
        $quote=$this->quote(); $this->send($quote); $intent=$this->succeeded($quote);
        $this->postJson('/api/stripe/quotes/webhook',[])->assertStatus(400);
        $this->webhook($intent,['account'=>'acct_other'])->assertOk();
        $this->webhook($intent,['livemode'=>true])->assertOk();
        $this->assertDatabaseCount('compras',0);
        $this->webhook($intent)->assertOk(); $this->webhook($intent)->assertOk(); $this->assertDatabaseCount('compras',1);
    }

    public function test_lost_creation_response_reuses_the_payload_and_idempotency_key(): void
    {
        $quote=$this->quote(); $this->send($quote); $this->stripe->loseFirst=true;
        try { app(CrmQuoteCheckout::class)->begin($quote,$quote->client); } catch(ValidationException) {}
        app(CrmQuoteCheckout::class)->begin($quote->fresh(),$quote->client);
        $this->assertCount(2,$this->stripe->creates); $this->assertSame($this->stripe->creates[0],$this->stripe->creates[1]);
        $this->assertCount(1,$this->stripe->intents);
    }

    public function test_stale_unknown_attempts_require_review_instead_of_creating_a_new_charge(): void
    {
        $quote=$this->quote(); $this->send($quote); $this->stripe->loseFirst=true;
        try { app(CrmQuoteCheckout::class)->begin($quote,$quote->client); } catch(ValidationException) {}
        $quote->fresh()->paymentOrder->update(['payment_started_at'=>now()->subDay()]);
        try { app(CrmQuoteCheckout::class)->begin($quote->fresh(),$quote->client); $this->fail('Recreated stale payment'); }
        catch(ValidationException) { $this->assertCount(1,$this->stripe->creates); }
    }

    public function test_reconciliation_recovers_confirmed_payments_without_the_browser_returning(): void
    {
        $quote=$this->quote(); $this->send($quote); $intent=$this->succeeded($quote); $this->stripe->intents[$intent['id']]=$intent;
        $this->artisan('quotes:reconcile-payments')->assertExitCode(0); $this->artisan('quotes:reconcile-payments')->assertExitCode(0);
        $this->assertSame('paid',$quote->fresh()->status); $this->assertDatabaseCount('compras',1);
    }

    public function test_quote_cannot_be_paid_before_delivery_or_after_its_validity_date(): void
    {
        $quote=$this->quote(); $this->actingAs($quote->client);
        $this->postJson(route('quotes.client.intent',$quote))->assertUnprocessable();
        $this->send($quote); $quote->update(['valid_until'=>now()->subDay()->toDateString()]);
        $this->postJson(route('quotes.client.intent',$quote))->assertUnprocessable(); $this->assertSame([],$this->stripe->creates);
    }

    public function test_original_template_renders_a_two_page_pdf_with_a_payment_link(): void
    {
        $quote=$this->quote(); $snapshot=app(CrmQuoteTemplates::class)->snapshot($quote);
        $pdf=(new CrmQuotePdf)->render($snapshot,'https://app.example.test/mis-presupuestos/1');
        $this->assertStringStartsWith('%PDF-',$pdf);
        $this->assertSame(2,preg_match_all('/\/Type\s*\/Page\b/',$pdf));
        $this->assertStringContainsString('/URI (https://app.example.test/mis-presupuestos/1)',$pdf);
    }

    private function batchPayload(): array
    {
        return ['uuid'=>(string)Str::uuid(),'batch_name'=>'Estrategia España · lote','servicio_id'=>$this->service->id,
            'template_id'=>CrmQuoteTemplate::first()->id,'title'=>'Propuesta jurídica','currency'=>'EUR','tax_percent'=>0,
            'followups_enabled'=>1,'content'=>config('crm_quotes.strategy'),'recipient_text'=>"nombre,email\nPersona A,one@example.test\nPersona B,two@example.test"];
    }

    public function test_import_preview_filters_invalid_duplicate_suppressed_and_internal_accounts_without_sending(): void
    {
        $this->actingAs($this->admin());
        EmailSuppression::create(['email'=>'blocked@example.test','reason'=>'hard_bounce','blocked_at'=>now()]);
        $payload=$this->batchPayload(); $payload['recipient_text']="nombre,correo\nAna,ONE@example.test\nDuplicado,one@example.test\nMalo,no-es-correo\nBloqueado,blocked@example.test\nInterno,admin@example.test";
        $this->post(route('crm.quote-batches.store'),$payload)->assertRedirect();
        $batch=CrmQuoteBatch::sole();
        $this->assertSame('draft',$batch->status); $this->assertDatabaseCount('crm_quotes',0); $this->assertDatabaseCount('leads',0);
        $this->assertSame(['blocked'=>2,'duplicate'=>1,'eligible'=>1,'invalid'=>1],$batch->recipients()->select('status')->selectRaw('COUNT(*) as aggregate')->groupBy('status')->pluck('aggregate','status')->all());
        $this->assertDatabaseCount('app_mail_logs',0);
        $this->get(route('crm.quote-batches.show',$batch))->assertOk()->assertViewHas('selectedCount',1)->assertSee('presupuestos por Amazon SES');
        $this->post(route('crm.quote-batches.store'),$payload)->assertRedirect();
        $this->assertDatabaseCount('crm_quote_batches',1); $this->assertDatabaseCount('crm_quote_batch_recipients',5);
        $this->get(route('crm.quote-batches.index'))->assertOk();
        $this->get(route('crm.quote-batches.preview',$batch))->assertOk()->assertSee('Nombre del representado');
        $this->get(route('crm.quote-batches.create'))->assertOk()->assertSee('Importar Excel');
        $this->get(route('crm.quote-batches.sample'))->assertOk()->assertSee('nombre,email');
    }

    public function test_import_accepts_csv_and_xlsx_headers_and_never_evaluates_formulas(): void
    {
        $this->actingAs($this->admin()); $payload=$this->batchPayload(); unset($payload['recipient_text']);
        $payload['recipients']=UploadedFile::fake()->createWithContent('lista.csv',"\xEF\xBB\xBFnombre;correo\nAna;ana@example.test\n");
        $this->post(route('crm.quote-batches.store'),$payload)->assertRedirect();
        $this->assertSame('ana@example.test',CrmQuoteBatchRecipient::sole()->email);
        $book=new \PhpOffice\PhpSpreadsheet\Spreadsheet;
        $book->getActiveSheet()->fromArray([['nombre','email'],['Persona Excel','excel@example.test'],['Fórmula','=CONCATENATE("not", "@example.test")']]);
        $path=tempnam(sys_get_temp_dir(),'sefar-quotes-');
        try {
            (new \PhpOffice\PhpSpreadsheet\Writer\Xlsx($book))->save($path);
            $records=app(CrmQuoteRecipientImporter::class)->read(new UploadedFile($path,'lista.xlsx',null,null,true));
            $this->assertCount(2,$records); $this->assertTrue($records[0]['valid']); $this->assertFalse($records[1]['valid']);
        } finally { $book->disconnectWorksheets(); unlink($path); }
    }

    public function test_confirmed_batch_sends_separate_quotes_only_through_ses_and_preserves_its_prices(): void
    {
        $person=$this->person(['email'=>'one@example.test']); $this->actingAs($this->admin());
        $this->post(route('crm.quote-batches.store'),$this->batchPayload())->assertRedirect(); $batch=CrmQuoteBatch::sole();
        $this->post(route('crm.quote-batches.confirm',$batch))->assertRedirect();
        $this->post(route('crm.quote-batches.confirm',$batch))->assertRedirect();
        $this->service->update(['precio'=>9999]);
        $this->artisan('quotes:send-batches',['--limit'=>1])->assertExitCode(0);
        $this->assertDatabaseCount('crm_quotes',1); $this->assertSame('sending',$batch->fresh()->status);
        $this->assertSame('2205.00',CrmQuote::first()->total); $this->assertSame($person->id,CrmQuote::first()->client_id);
        $this->artisan('quotes:send-batches')->assertExitCode(0); $this->artisan('quotes:send-batches')->assertExitCode(0);
        $this->assertDatabaseCount('crm_quotes',2); $this->assertDatabaseCount('users',2); $this->assertDatabaseCount('leads',1);
        $this->assertSame('completed',$batch->fresh()->status); $this->assertSame(['ses'],AppMailLog::pluck('provider')->unique()->values()->all());
        foreach (app(\Illuminate\Mail\MailManager::class)->mailer('array')->getSymfonyTransport()->messages() as $message) $this->assertCount(1,$message->getOriginalMessage()->getTo());
        Carbon::setTestNow(now()->addDays(15)); $this->artisan('followups:crm-quotes')->assertExitCode(0);
        $this->assertDatabaseCount('crm_quote_deliveries',4); $this->assertSame(['ses'],AppMailLog::pluck('provider')->unique()->values()->all());
    }

    public function test_batch_rechecks_suppressions_and_cancel_prevents_pending_deliveries(): void
    {
        $this->actingAs($this->admin()); $this->post(route('crm.quote-batches.store'),$this->batchPayload()); $batch=CrmQuoteBatch::sole();
        app(CrmQuoteBatchService::class)->confirm($batch);
        EmailSuppression::create(['email'=>'one@example.test','reason'=>'hard_bounce','blocked_at'=>now()]);
        $this->artisan('quotes:send-batches',['--limit'=>1])->assertExitCode(0);
        $this->assertSame('skipped',$batch->recipients()->where('email','one@example.test')->first()->status); $this->assertDatabaseCount('app_mail_logs',0);
        $this->post(route('crm.quote-batches.cancel',$batch))->assertRedirect();
        $this->artisan('quotes:send-batches')->assertExitCode(0);
        $this->assertSame('cancelled',$batch->fresh()->status); $this->assertDatabaseCount('crm_quotes',0);
    }

    public function test_ses_permission_rejection_is_visible_and_a_successful_retry_resumes_followups(): void
    {
        $quote=$this->quote(); $quote->profile->update(['delivery_provider'=>'ses']);
        $this->rejectSesForPermissions();
        $this->assertFalse(app(CrmQuoteDeliveryService::class)->send($quote));
        $delivery=$quote->deliveries()->sole(); $log=$delivery->mailLog;
        $this->assertSame('failed',$delivery->status); $this->assertSame('ses_access_denied',$delivery->error_code);
        $this->assertSame('AccessDeniedException',$log->error_code); $this->assertNull($log->provider_message_id);
        $this->assertNull($log->accepted_at); $this->assertSame('ses_access_denied',$quote->fresh()->profile->stop_reason);
        $this->actingAs($this->admin())->get(route('crm.quotes.show',$quote))->assertOk()
            ->assertSee('Envío rechazado')->assertSee('AccessDeniedException')->assertSee('ses:SendRawEmail');
        $this->restoreFakeSes();
        $this->assertTrue(app(CrmQuoteDeliveryService::class)->send($quote->fresh()));
        $profile=$quote->fresh()->profile;
        $this->assertNull($profile->stopped_at); $this->assertNull($profile->stop_reason);
        $this->assertTrue($profile->next_followup_at->equalTo(now()->addDays(15)));
        $this->assertSame('failed',$delivery->fresh()->status);
        $this->assertSame(1,$quote->deliveries()->where('status','sent')->count());
    }

    public function test_recovery_previews_without_writing_and_reuses_quotes_rejected_before_batch_cancellation(): void
    {
        $this->actingAs($this->admin()); $this->post(route('crm.quote-batches.store'),$this->batchPayload())->assertRedirect();
        $batch=CrmQuoteBatch::sole(); $service=app(CrmQuoteBatchService::class); $service->confirm($batch);
        $this->rejectSesForPermissions(); $row=$batch->recipients()->orderBy('id')->first(); $service->process($row);
        $this->assertSame('failed',$row->fresh()->status); $quote=$row->fresh()->quote; $quoteId=$quote->id;
        // Older releases labelled even an explicit SES rejection as uncertain.
        $delivery=$quote->deliveries()->sole(); $delivery->update(['status'=>'uncertain','error_code'=>'delivery_unconfirmed']);
        $quote->profile->update(['stopped_at'=>now(),'stop_reason'=>'delivery_unconfirmed']); $row->update(['status'=>'uncertain']);
        $service->cancel($batch->fresh());
        $before=$this->get(route('crm.quotes.dashboard'))->assertOk()->viewData('dashboard');
        $this->assertSame(1,$before['stats']['mail_issues']);
        $this->artisan('quotes:recover-rejected',['--batch'=>$batch->id])->expectsOutputToContain('Recuperables: 2')->assertExitCode(0);
        $this->assertSame('cancelled',$batch->fresh()->status); $this->assertSame('uncertain',$delivery->fresh()->status);
        $this->assertDatabaseCount('crm_quotes',1); $this->assertDatabaseCount('app_mail_logs',1);
        $this->artisan('quotes:recover-rejected',['--batch'=>$batch->id,'--write'=>true])
            ->expectsOutputToContain('Envíe primero una prueba SES')->assertExitCode(1);
        $this->recordSuccessfulFakeSesTest();
        $this->artisan('quotes:recover-rejected',['--batch'=>$batch->id,'--write'=>true])
            ->expectsOutputToContain('Destinatarios programados: 2')->assertExitCode(0);
        $this->assertDatabaseCount('crm_quotes',1); $this->assertSame('failed',$delivery->fresh()->status);
        $this->assertSame($quoteId,$row->fresh()->crm_quote_id); $this->assertNull($quote->fresh()->profile->stopped_at);
        $this->artisan('quotes:send-batches')->assertExitCode(0); $this->artisan('quotes:send-batches')->assertExitCode(0);
        $this->assertDatabaseCount('crm_quotes',2); $this->assertDatabaseCount('crm_quote_deliveries',3);
        $this->assertSame($quoteId,$row->fresh()->crm_quote_id); $this->assertSame('completed',$batch->fresh()->status);
        $this->assertSame(2,$batch->recipients()->where('status','sent')->count());
        $this->assertSame(2,AppMailLog::where('is_test',false)->where('status','accepted')->count());
        $this->assertSame(0,app(CrmQuoteBatchRecovery::class)->queue($batch->id));
        $after=$this->get(route('crm.quotes.dashboard'))->assertOk()->viewData('dashboard');
        $this->assertSame(0,$after['stats']['mail_issues']);
        $this->assertSame(2,$after['stats']['sent']);
    }

    public function test_recovery_excludes_accepted_ambiguous_paid_answered_archived_or_changed_quotes(): void
    {
        $cases=['denied','provider_id','accepted_at','delivered_at','bounced_at','complained_at','timeout','unlinked','sent','payment','responded','manual','archived','revision','expired','other_service','another_attempt'];
        $this->actingAs($this->admin()); $payload=$this->batchPayload();
        $payload['recipient_text']="nombre,email\n".implode("\n",array_map(fn ($case)=>$case.','.$case.'@example.test',$cases));
        $this->post(route('crm.quote-batches.store'),$payload)->assertRedirect(); $batch=CrmQuoteBatch::sole();
        app(CrmQuoteBatchService::class)->confirm($batch); $batch->refresh();
        foreach ($batch->recipients()->orderBy('id')->get() as $row) {
            $case=$row->name; $quote=$this->quote($this->person(['email'=>$row->email]));
            $quote->profile->update(['delivery_provider'=>'ses','stopped_at'=>now(),'stop_reason'=>'delivery_unconfirmed']);
            $log=AppMailLog::create(['provider'=>'ses','from_email'=>'sending@example.test','recipients'=>[$row->email],
                'status'=>'failed','error_code'=>$case==='timeout'?'transport_error':'AccessDeniedException']);
            if ($case==='provider_id') $log->update(['provider_message_id'=>'already-accepted']);
            if (in_array($case,['accepted_at','delivered_at','bounced_at','complained_at'],true)) $log->update([$case=>now()]);
            $token=bin2hex(random_bytes(32));
            $attempt=$quote->deliveries()->create(['revision'=>1,'kind'=>'initial','reservation_key'=>(string)Str::uuid(),
                'token_hash'=>hash('sha256',$token),'token'=>$token,'snapshot'=>[],'recipient_email'=>$row->email,
                'status'=>$case==='sent'?'sent':'uncertain','app_mail_log_id'=>$case==='unlinked'?null:$log->id]);
            if ($case==='payment') $quote->paymentOrders()->create(['uuid'=>(string)Str::uuid(),'user_id'=>$quote->client_id,
                'revision'=>1,'amount'=>441,'currency'=>'EUR','status'=>'failed','stripe_mode'=>'test','snapshot'=>[]]);
            if ($case==='responded') $quote->profile->update(['responded_at'=>now()]);
            if ($case==='manual') $quote->profile->update(['stop_reason'=>'manual']);
            if ($case==='revision') $quote->profile->update(['revision'=>2]);
            if ($case==='expired') { $quote->update(['valid_until'=>now()->subDay()]); $quote->profile->update(['content'=>[]]); }
            if ($case==='other_service') $quote->update(['servicio_id'=>Servicio::where('id','!=',$this->service->id)->value('id')]);
            if ($case==='another_attempt') $attempt->replicate()->fill(['reservation_key'=>(string)Str::uuid(),
                'token_hash'=>hash('sha256',random_bytes(32)),'app_mail_log_id'=>null])->save();
            $row->update(['crm_quote_id'=>$quote->id,'status'=>'uncertain']);
            if ($case==='archived') $quote->delete();
        }
        $recovery=app(CrmQuoteBatchRecovery::class);
        $report=collect($recovery->inspect($batch));
        $this->assertSame(['denied'],$report->where('eligible',true)->map(fn ($r)=>$r['row']->name)->values()->all());
        $this->recordSuccessfulFakeSesTest();
        $this->assertSame(1,$recovery->queue($batch->id));
        $this->assertSame(['denied'],$batch->recipients()->where('status','pending')->pluck('name')->all());
        $this->assertSame(count($cases)-1,$batch->recipients()->where('status','uncertain')->count());
        $this->assertDatabaseCount('crm_quotes',count($cases));
    }

    public function test_recovery_refuses_a_batch_with_an_active_send(): void
    {
        $this->actingAs($this->admin()); $this->post(route('crm.quote-batches.store'),$this->batchPayload()); $batch=CrmQuoteBatch::sole();
        app(CrmQuoteBatchService::class)->confirm($batch);
        $batch->recipients()->orderBy('id')->first()->update(['status'=>'processing']);
        $this->artisan('quotes:recover-rejected',['--batch'=>$batch->id])->expectsOutputToContain('Hay un envío en curso')->assertExitCode(1);
        $this->assertDatabaseCount('app_mail_logs',0); $this->assertDatabaseCount('crm_quotes',0);
    }

    private function rejectSesForPermissions(): void
    {
        $this->mock(AppMailSesFactory::class)->shouldReceive('make')->andThrow(new \Aws\Exception\AwsException(
            'Private provider details',new \Aws\Command('SendEmail'),['code'=>'AccessDeniedException']));
    }

    private function restoreFakeSes(): void
    {
        $this->mock(AppMailSesFactory::class)->shouldReceive('make')
            ->andReturnUsing(fn ()=>app(\Illuminate\Mail\MailManager::class)->mailer('array')->getSymfonyTransport());
    }

    private function recordSuccessfulFakeSesTest(): void
    {
        $this->restoreFakeSes();
        $this->artisan('migrate',['--path'=>'database/migrations/2026_05_07_100000_create_settings_table.php'])->assertExitCode(0);
        $this->post(route('admin.integrations.app-mail.test'),['provider'=>'ses','recipient'=>'test@example.test'])->assertSessionHasNoErrors()->assertRedirect();
    }

    public function test_missing_ses_configuration_preserves_the_batch_without_smtp_fallback(): void
    {
        $this->actingAs($this->admin()); $this->post(route('crm.quote-batches.store'),$this->batchPayload()); $batch=CrmQuoteBatch::sole();
        config(['app_mail.ses.key'=>null]);
        $this->post(route('crm.quote-batches.confirm',$batch))->assertSessionHasErrors('batch');
        $this->artisan('quotes:send-batches')->assertExitCode(0); $this->assertDatabaseCount('app_mail_logs',0);
        $this->assertSame('draft',$batch->fresh()->status);
    }

    public function test_imported_contact_list_is_restricted_to_administrators(): void
    {
        $this->actingAs($this->person());
        $this->get(route('crm.quote-batches.index'))->assertForbidden();
        $this->get(route('crm.quote-batches.create'))->assertForbidden();
        $this->post(route('crm.quote-batches.store'),$this->batchPayload())->assertForbidden();
        $this->assertDatabaseCount('crm_quote_batches',0);
    }

    public function test_webhook_may_confirm_while_the_intent_creation_response_is_still_in_flight(): void
    {
        $quote=$this->quote(); $this->send($quote);
        $this->stripe->onCreate=function ($intent) use ($quote) {
            app(CrmQuoteCheckout::class)->confirm($quote->fresh()->paymentOrder,array_replace($intent,['status'=>'succeeded','amount_received'=>220500]));
        };
        $this->assertTrue(app(CrmQuoteCheckout::class)->begin($quote,$quote->client)['paid']);
        $this->assertDatabaseCount('compras',1); $this->assertDatabaseCount('facturas',1); $this->assertSame('paid',$quote->fresh()->status);
    }

    public function test_paid_receipt_preserves_the_service_when_the_catalog_entry_is_removed(): void
    {
        $quote=$this->quote(); $this->send($quote); $intent=$this->succeeded($quote);
        $this->service->delete();
        app(CrmQuoteCheckout::class)->confirm($quote->fresh()->paymentOrder,$intent);
        $order=$quote->fresh()->paymentOrder;
        $this->assertSame('paid',$order->status); $this->assertSame(config('crm_quote_approved.spain.service_name'),$order->snapshot['service_name']);
        $html=view('crm.quotes.receipt',['quote'=>$quote->fresh(),'order'=>$order])->render();
        $this->assertStringContainsString(config('crm_quote_approved.spain.service_name'),$html); $this->assertSame(config('crm_quote_approved.spain.service_name'),Compras::sole()->servicio_hs_id);
    }

    public function test_import_limits_reject_oversized_lists_before_creating_a_batch(): void
    {
        $this->actingAs($this->admin()); config(['crm_quotes.max_import_rows'=>1]);
        $this->post(route('crm.quote-batches.store'),$this->batchPayload())->assertSessionHasErrors('recipients');
        $this->assertDatabaseCount('crm_quote_batches',0); $this->assertDatabaseCount('crm_quote_batch_recipients',0);
    }

    public function test_repeated_batch_processing_and_interrupted_sends_are_not_duplicated(): void
    {
        $this->actingAs($this->admin()); $this->post(route('crm.quote-batches.store'),$this->batchPayload()); $batch=CrmQuoteBatch::sole();
        $service=app(CrmQuoteBatchService::class); $service->confirm($batch); $row=$batch->recipients()->orderBy('id')->first();
        $service->process($row); $service->process($row->fresh());
        $this->assertDatabaseCount('crm_quotes',1); $this->assertDatabaseCount('app_mail_logs',1);
        $batch->recipients()->where('status','pending')->update(['status'=>'processing','updated_at'=>now()->subMinutes(15)]);
        $this->artisan('quotes:send-batches')->assertExitCode(0);
        $this->assertSame('completed_with_issues',$batch->fresh()->status); $this->assertDatabaseCount('app_mail_logs',1);
    }

    public function test_unpublished_edits_do_not_replace_the_sent_proposal_in_the_represented_account(): void
    {
        $quote=$this->quote(); $this->send($quote); $this->actingAs($this->admin());
        $data=$this->payload($quote->client); $data['title']='Borrador interno sin publicar'; $data['content']['headline']='Nuevo texto interno';
        $this->put(route('crm.quotes.update',$quote),$data)->assertRedirect();
        $this->actingAs($quote->client)->get(route('quotes.client.show',$quote))->assertOk()->assertSee('2.205 EUR')
            ->assertDontSee('Borrador interno sin publicar')->assertDontSee('Nuevo texto interno')->assertDontSee('id="quote-pay-now"',false);
        $this->get(route('quotes.client.index'))->assertOk()->assertSee('2.205 EUR')->assertDontSee('Borrador interno sin publicar');
    }

    public function test_recording_acceptance_stops_followups_and_keeps_the_delivered_proposal_payable(): void
    {
        $quote=$this->quote(); $this->send($quote); $this->actingAs($this->admin());
        $this->post(route('crm.quotes.response',$quote),['kind'=>'accepted','message'=>'Aceptación recibida por correo'])->assertRedirect();
        $this->assertSame('accepted',$quote->fresh()->status); $this->assertSame(1,$quote->fresh()->profile->revision);
        $this->assertSame('accepted',$quote->fresh()->profile->stop_reason);
        $this->actingAs($quote->client)->postJson(route('quotes.client.intent',$quote))->assertOk();
    }
    public function test_multiple_browser_keys_for_one_abono_remain_bound_after_confirmation(): void
    {
        $quote=$this->quote(); $this->send($quote); $checkout=app(CrmQuoteCheckout::class);
        $first=['payment_option'=>'installment','installment_amount'=>'1102.50','payment_key'=>(string)Str::uuid()];
        $second=array_replace($first,['payment_key'=>(string)Str::uuid()]);
        $checkout->begin($quote,$quote->client,$first); $result=$checkout->begin($quote->fresh(),$quote->client,$second);
        $order=$quote->fresh()->activePaymentOrder;
        $intent=array_replace($this->stripe->intents[$order->payment_intent_id],['status'=>'succeeded','amount_received'=>110250]);
        $checkout->confirm($order,$intent);
        $replayed=$checkout->begin($quote->fresh(),$quote->client,$second);
        $this->assertSame($result['payment_reference'],$replayed['payment_reference']); $this->assertTrue($replayed['payment_confirmed']);
        $this->assertDatabaseCount('crm_quote_payment_orders',1); $this->assertDatabaseCount('compras',1); $this->assertCount(1,$this->stripe->creates);
    }

    public function test_a_second_request_cannot_create_an_intent_during_the_first_creation(): void
    {
        $quote=$this->quote(); $this->send($quote); $blocked=false;
        $this->stripe->onCreate=function () use ($quote,&$blocked) {
            try { app(CrmQuoteCheckout::class)->begin($quote->fresh(),$quote->client); }
            catch (ValidationException) { $blocked=true; }
        };
        app(CrmQuoteCheckout::class)->begin($quote,$quote->client);
        $this->assertTrue($blocked); $this->assertDatabaseCount('crm_quote_payment_orders',1); $this->assertCount(1,$this->stripe->creates);
    }

    public function test_lost_cancellation_response_is_reconciled_before_another_payment(): void
    {
        $quote=$this->quote(); $this->send($quote); $checkout=app(CrmQuoteCheckout::class);
        $checkout->begin($quote,$quote->client); $order=$quote->fresh()->activePaymentOrder; $this->stripe->loseCancelResponse=true;
        $this->actingAs($quote->client)->postJson(route('quotes.client.cancel-payment',$quote))->assertUnprocessable();
        $this->assertSame('uncertain',$order->fresh()->status);
        $this->getJson(route('quotes.client.complete',['quote'=>$quote,'payment_reference'=>$order->uuid]))->assertOk()->assertJsonPath('payment_status','canceled');
        $this->assertNull($quote->fresh()->activePaymentOrder); $this->assertDatabaseCount('compras',0); $this->assertCount(1,$this->stripe->creates);
    }

    public function test_installment_migration_preserves_existing_orders_and_marks_only_unpaid_orders_active(): void
    {
        $migration=require database_path('migrations/2026_12_01_140000_allow_installments_for_crm_quotes.php'); $migration->down();
        $quote=$this->quote(); $snapshot=app(CrmQuoteTemplates::class)->snapshot($quote);
        $legacy=$quote->paymentOrders()->create(['uuid'=>(string)Str::uuid(),'user_id'=>$quote->client_id,'revision'=>1,'amount'=>2205,'currency'=>'EUR',
            'status'=>'pending','stripe_mode'=>'test','snapshot'=>$snapshot,'payment_started_at'=>now(),'payment_intent_id'=>'pi_legacy']);
        $paidQuote=$this->quote($quote->client);
        $paid=$paidQuote->paymentOrders()->create(['uuid'=>(string)Str::uuid(),'user_id'=>$quote->client_id,'revision'=>1,'amount'=>2205,'currency'=>'EUR',
            'status'=>'paid','stripe_mode'=>'test','snapshot'=>$snapshot,'payment_started_at'=>now(),'payment_intent_id'=>'pi_legacypaid','paid_at'=>now()]);
        $columns=Schema::getColumnListing('users'); $migration->up();
        $this->assertSame($quote->id,$legacy->fresh()->active_quote_id); $this->assertNull($paid->fresh()->active_quote_id);
        $this->assertSame(1,$legacy->fresh()->sequence); $this->assertSame('2205.00',$legacy->fresh()->amount);
        $this->assertSame($columns,Schema::getColumnListing('users'));
    }

    public function test_a_single_abono_prevents_a_rollback_that_cannot_represent_the_remaining_balance(): void
    {
        $quote=$this->quote(); $this->send($quote); $this->abono($quote,'1102.50');
        $migration=require database_path('migrations/2026_12_01_140000_allow_installments_for_crm_quotes.php');
        try { $migration->down(); $this->fail('Rollback lost installment support'); }
        catch (\RuntimeException) {
            $this->assertTrue(Schema::hasColumn('crm_quote_payment_orders','payment_summary'));
            $this->assertSame(110250,$quote->fresh()->balanceCents()); $this->assertDatabaseCount('facturas',1);
        }
    }

    public function test_portugal_quote_below_two_thousand_requires_one_full_payment(): void
    {
        $person=$this->person(); $this->actingAs($this->admin()); $service=Servicio::where('nombre','Auditoría de Expedientes')->first();
        $this->post(route('crm.quotes.store'),['client_id'=>$person->id,'servicio_id'=>$service->id])->assertRedirect();
        $quote=CrmQuote::sole(); $this->send($quote);
        $this->actingAs($person)->postJson(route('quotes.client.intent',$quote),['payment_option'=>'installment',
            'installment_amount'=>'119.80','payment_key'=>(string)Str::uuid()])->assertUnprocessable();
        $this->assertDatabaseCount('crm_quote_payment_orders',0);
        $this->postJson(route('quotes.client.intent',$quote),['payment_option'=>'full','payment_key'=>(string)Str::uuid()])->assertOk()
            ->assertJsonPath('amount','599.00');
        $this->assertDatabaseCount('crm_quote_payment_orders',1);
    }

    public function test_approved_templates_migrate_with_a_config_cache_that_predates_the_new_file(): void
    {
        config(['crm_quote_approved'=>null]);
        $migration=require database_path('migrations/2026_12_01_160000_update_approved_crm_quote_templates.php');
        $migration->up();
        $service=Servicio::where('nombre','Auditoría de Expedientes')->first();
        $content=CrmQuoteTemplate::where('servicio_id',$service->id)->first()->content;
        $this->assertSame('Conoce tu expediente, tus derechos y tus posibilidades de avanzar.',$content['email_subject']);
        $this->assertSame('599.00',$content['unit_price']);
    }

    private function sefardiService(): Servicio
    {
        $service=Servicio::create(['nombre'=>'Nacionalidad Española por origen Sefardí','id_hubspot'=>'Española Sefardi','precio'=>299]);
        $migration=require database_path('migrations/2026_12_14_180000_add_sefardi_2026_quote_template.php');
        $migration->up();
        return $service;
    }

    public function test_sefardi_offer_is_associated_without_changing_catalog_or_discarding_an_older_template(): void
    {
        $service=Servicio::create(['nombre'=>'Nacionalidad Española por origen Sefardí','id_hubspot'=>'Española Sefardi','precio'=>299]);
        $old=CrmQuoteTemplate::create(['name'=>'Anterior','slug'=>'anterior-sefardi','servicio_id'=>$service->id,
            'content'=>['headline'=>'Condiciones anteriores'],'revision'=>3]);
        $migration=require database_path('migrations/2026_12_14_180000_add_sefardi_2026_quote_template.php');
        $migration->up();

        $new=CrmQuoteTemplate::where('servicio_id',$service->id)->firstOrFail();
        $this->assertSame('sefardi_2026',$new->content['layout']);
        $this->assertSame('8311.00',$new->content['unit_price']);
        $this->assertSame(299,$service->fresh()->precio);
        $this->assertNull($old->fresh()->servicio_id);
        $this->assertSame('Condiciones anteriores',$old->fresh()->content['headline']);
        $this->assertSame(3,$old->fresh()->revision);
    }

    public function test_sefardi_offer_sends_the_requested_copy_caps_validity_and_requires_thirty_percent_initially(): void
    {
        $service=$this->sefardiService(); $person=$this->person();
        $this->actingAs($this->admin())->post(route('crm.quotes.store'),['client_id'=>$person->id,'servicio_id'=>$service->id])->assertRedirect();
        $quote=CrmQuote::sole();
        $this->assertSame('8311.00',$quote->subtotal);
        $this->assertStringContainsString('4.302 sefardíes',$quote->profile->content['email_body']);
        $this->assertStringContainsString('FCJE 546 €',$quote->profile->content['conditions']);

        Carbon::setTestNow(Carbon::parse('2026-12-27T15:00:00Z'));
        $delivery=$this->send($quote);
        $this->assertSame('2026-12-31',$quote->fresh()->valid_until->toDateString());
        $message=app(\Illuminate\Mail\MailManager::class)->mailer('array')->getSymfonyTransport()->messages()->last()->getOriginalMessage();
        $this->assertStringContainsString('2.493,30 EUR',$message->getHtmlBody());
        $this->assertStringContainsString('2.493,30 EUR',$message->getTextBody());
        $this->assertStringContainsString('8.311 EUR',$message->getHtmlBody());
        $this->assertStringNotContainsString('8.311,00 EUR',$message->getHtmlBody());
        $this->assertStringContainsString('4.302 sefardíes',$message->getHtmlBody());
        $this->assertSame(249330,app(CrmQuoteCheckout::class)->progress($quote->fresh())['minimum_cents']);

        $this->actingAs($person)->postJson(route('quotes.client.intent',$quote),[
            'payment_option'=>'installment','installment_amount'=>'2493.29','payment_key'=>(string)Str::uuid(),
        ])->assertUnprocessable();
        $this->assertDatabaseCount('crm_quote_payment_orders',0);
        $this->abono($quote,'2493.30');
        $this->assertSame('partially_paid',$quote->fresh()->status);
        Carbon::setTestNow(Carbon::parse('2027-01-02T15:00:00Z'));
        app(CrmQuoteCheckout::class)->assertPayable($quote->fresh());
        $this->assertSame(581770,$quote->fresh()->balanceCents());
    }

    public function test_sefardi_offer_is_not_sent_after_2026_or_with_a_different_fee(): void
    {
        $service=$this->sefardiService(); $person=$this->person();
        $this->actingAs($this->admin())->post(route('crm.quotes.store'),['client_id'=>$person->id,'servicio_id'=>$service->id])->assertRedirect();
        $quote=CrmQuote::sole();

        $quote->update(['subtotal'=>8300,'total'=>8300]);
        try {
            app(CrmQuoteDeliveryService::class)->send($quote->fresh());
            $this->fail('La oferta no debe enviarse con honorarios distintos.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('send',$e->errors());
        }
        $this->assertDatabaseCount('crm_quote_deliveries',0);

        $quote->update(['subtotal'=>8311,'total'=>8311]);
        Carbon::setTestNow(Carbon::parse('2027-01-01T15:00:00Z'));
        try {
            app(CrmQuoteDeliveryService::class)->send($quote->fresh());
            $this->fail('La oferta vencida no debe enviarse en 2027.');
        } catch (ValidationException $e) {
            $this->assertStringContainsString('venció',$e->errors()['send'][0]);
        }
        $this->assertDatabaseCount('crm_quote_deliveries',0);
    }

    public function test_sefardi_budget_renders_as_a_two_page_pdf_with_a_payment_link(): void
    {
        $service=$this->sefardiService(); $person=$this->person();
        $this->actingAs($this->admin())->post(route('crm.quotes.store'),['client_id'=>$person->id,'servicio_id'=>$service->id])->assertRedirect();
        $snapshot=app(CrmQuoteTemplates::class)->snapshot(CrmQuote::sole());
        $pdf=(new CrmQuotePdf)->render($snapshot,'https://app.example.test/mis-presupuestos/1');
        $this->assertStringStartsWith('%PDF-',$pdf);
        $this->assertSame(2,preg_match_all('/\/Type\s*\/Page\b/',$pdf));
        $this->assertStringContainsString('/URI (https://app.example.test/mis-presupuestos/1)',$pdf);
    }

    public function test_updated_sefardi_design_can_be_used_in_2027_without_the_expired_offer(): void
    {
        $service=$this->sefardiService(); $person=$this->person();
        $this->actingAs($this->admin())->post(route('crm.quotes.store'),['client_id'=>$person->id,'servicio_id'=>$service->id])->assertRedirect();
        $quote=CrmQuote::sole();
        $content=array_replace($quote->profile->content,[
            'layout'=>'sefardi_general','unit_price'=>'11311.00',
            'email_body'=>'Respetado/a {{nombre}}, le presentamos sus honorarios vigentes de 11.311 €.',
            'conditions'=>'Condiciones vigentes para 2027.',
        ]);
        $quote->profile->update(['content'=>$content]);
        $quote->update(['subtotal'=>11311,'total'=>11311]);
        $quote->items()->update(['unit_price'=>11311,'amount'=>11311]);
        Carbon::setTestNow(Carbon::parse('2027-01-02T15:00:00Z'));

        $this->send($quote);
        $this->assertSame('2027-01-09',$quote->fresh()->valid_until->toDateString());
        $this->assertSame(226220,app(CrmQuoteCheckout::class)->progress($quote->fresh())['minimum_cents']);
        $this->assertSame('naturaleza-sefardi.png',basename(app(\App\Services\CrmQuoteEmail::class)->data(
            app(CrmQuoteTemplates::class)->snapshot($quote->fresh())
        )['hero']['path']));
    }

    private function abono(CrmQuote $quote,string $amount,?string $key=null): CrmQuotePaymentOrder
    {
        $selection=['payment_option'=>'installment','installment_amount'=>$amount,'payment_key'=>$key??(string)Str::uuid()];
        app(CrmQuoteCheckout::class)->begin($quote->fresh(),$quote->client,$selection);
        $order=$quote->fresh()->activePaymentOrder;
        $intent=array_replace($this->stripe->intents[$order->payment_intent_id],['status'=>'succeeded','amount_received'=>\App\Support\QuoteMoney::cents($amount)]);
        $this->stripe->intents[$order->payment_intent_id]=$intent;
        app(CrmQuoteCheckout::class)->confirm($order,$intent);
        return $order->fresh();
    }

    public function test_admin_records_an_external_payment_once_and_the_customer_can_pay_the_remaining_balance(): void
    {
        $quote=$this->quote(); $this->send($quote); $admin=$this->admin();
        $input=['amount'=>'500.30','method'=>'transfer','reference'=>'BANK-123','paid_on'=>'2026-11-30','confirmed'=>'1'];
        $this->actingAs($admin)->post(route('crm.quotes.external-payment',$quote),$input)->assertRedirect();
        $this->post(route('crm.quotes.external-payment',$quote),$input)->assertRedirect();
        $quote=$quote->fresh(); $order=$quote->paymentOrders()->sole();
        $this->assertSame('partially_paid',$quote->status); $this->assertSame(170470,$quote->balanceCents());
        $this->assertSame('BANK-123',$order->external_reference); $this->assertSame($admin->id,$order->recorded_by_user_id);
        $this->assertSame('manual',$order->receipt_status); $this->assertDatabaseCount('compras',1); $this->assertDatabaseCount('facturas',1);
        $this->get(route('crm.quotes.show',$quote))->assertOk()->assertSee('Transferencia bancaria')->assertSee('BANK-123')->assertSee('1.704,70 EUR');
        $receipt=view('crm.quotes.receipt',['order'=>$order,'quote'=>$quote])->render();
        $this->assertStringContainsString('registrado por el equipo',$receipt);
        $this->assertStringNotContainsString('confirmado a través de la pasarela',$receipt);
        $this->artisan('quotes:reconcile-payments')->assertExitCode(0); Queue::assertNotPushed(SendCrmQuoteReceipt::class);
        $this->actingAs($quote->client)->postJson(route('quotes.client.intent',$quote),['payment_option'=>'full'])->assertOk()->assertJsonPath('amount','1704.70');
        $this->assertSame(170470,$this->stripe->creates[0]['payload']['amount']);
    }

    public function test_external_payment_requires_authorization_verification_a_valid_balance_and_no_pending_stripe_payment(): void
    {
        $quote=$this->quote(); $this->send($quote);
        $input=['amount'=>'500.00','method'=>'transfer','reference'=>'BANK-123','paid_on'=>'2026-12-01','confirmed'=>'1'];
        $this->actingAs($quote->client)->post(route('crm.quotes.external-payment',$quote),$input)->assertForbidden();
        $this->actingAs($this->admin());
        $this->post(route('crm.quotes.external-payment',$quote),array_replace($input,['confirmed'=>'0']))->assertSessionHasErrors('confirmed');
        $this->post(route('crm.quotes.external-payment',$quote),array_replace($input,['amount'=>'2205.01']))->assertSessionHasErrors('amount');
        $this->post(route('crm.quotes.external-payment',$quote),array_replace($input,['paid_on'=>'2026-12-02']))->assertSessionHasErrors('paid_on');
        app(CrmQuoteCheckout::class)->begin($quote,$quote->client);
        $this->post(route('crm.quotes.external-payment',$quote),$input)->assertSessionHasErrors('payment');
        $this->assertDatabaseCount('compras',0); $this->assertDatabaseCount('facturas',0);
    }

    public function test_an_external_reference_cannot_be_credited_to_two_quotes(): void
    {
        $first=$this->quote(); $this->send($first);
        $second=$this->quote($this->person(['email'=>'second@example.test'])); $this->send($second);
        $input=['amount'=>'500.00','method'=>'transfer','reference'=>'BANK-123','paid_on'=>'2026-12-01','confirmed'=>'1'];
        $this->actingAs($this->admin())->post(route('crm.quotes.external-payment',$first),$input)->assertRedirect();
        $input['reference']=' bank-123 ';
        $this->post(route('crm.quotes.external-payment',$second),$input)->assertSessionHasErrors('reference');
        $this->assertSame(0,$second->fresh()->paidCents()); $this->assertDatabaseCount('compras',1);
    }

    private function quickPayment(int $amount=199): \App\Models\QuickPayment
    {
        config(['services.stripe.secret'=>'sk_live_fixture']);
        return \App\Models\QuickPayment::create(['uuid'=>(string)Str::uuid(),'token_hash'=>hash('sha256',(string)Str::uuid()),
            'payment_concept'=>'Nacionalidad Española','payer_name'=>'Pagador','payer_email'=>'payer@example.test',
            'amount_minor'=>$amount,'currency'=>'EUR','status'=>'paid','stripe_mode'=>'live','payment_intent_id'=>'pi_'.Str::random(18),'paid_at'=>now()]);
    }

    public function test_confirmed_quick_payment_can_be_applied_to_the_clients_quote_without_a_second_receipt_or_charge(): void
    {
        $quote=$this->quote(); $this->send($quote); $payment=$this->quickPayment(); $admin=$this->admin();
        $this->actingAs($admin)->get(route('quick-payments.admin.index',['client_q'=>$quote->client->email]))
            ->assertOk()->assertSee($quote->quote_number)->assertSee('Presupuesto del representado');
        $input=['client_id'=>$quote->client_id,'quote_id'=>$quote->id,'payment_concept'=>'Nacionalidad Española','note'=>'Pago verificado'];
        $this->post(route('quick-payments.admin.match',$payment),$input)->assertRedirect()->assertSessionHasNoErrors();
        $this->post(route('quick-payments.admin.match',$payment),$input)->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame('partially_paid',$quote->fresh()->status); $this->assertSame(220301,$quote->fresh()->balanceCents());
        $order=$quote->paymentOrders()->sole(); $this->assertSame($payment->payment_intent_id,$order->payment_intent_id);
        $this->assertSame($payment->fresh()->factura_id,$order->factura_id); $this->assertSame($admin->id,$order->recorded_by_user_id);
        $this->assertDatabaseCount('facturas',1); $this->assertDatabaseCount('compras',1); $this->assertCount(0,$this->stripe->creates);
        $this->assertSame('scheduled',$quote->fresh()->balanceFollowup->status);
        $this->get(route('crm.quotes.show',$quote))->assertOk()->assertSee('Pago rápido')->assertSee('Conciliado por '.$admin->name);
    }

    public function test_applying_a_quick_payment_to_a_quote_requires_budget_administration_permission(): void
    {
        $quote=$this->quote(); $this->send($quote); $payment=$this->quickPayment();
        $employee=$this->person(['email'=>'payments@example.test']); $employee->givePermissionTo('admin.payments');
        $this->actingAs($employee)->post(route('quick-payments.admin.match',$payment),[
            'client_id'=>$quote->client_id,'quote_id'=>$quote->id,'payment_concept'=>'Servicio','note'=>'Verificado',
        ])->assertForbidden();
        $this->post(route('quick-payments.admin.quote',$payment),['quote_id'=>$quote->id])->assertForbidden();
        $this->assertDatabaseCount('compras',0); $this->assertSame(0,$quote->fresh()->paidCents());
    }

    public function test_an_already_conciliated_quick_payment_can_be_applied_to_a_quote(): void
    {
        $quote=$this->quote(); $this->send($quote); $payment=$this->quickPayment(); $admin=$this->admin();
        $this->actingAs($admin)->post(route('quick-payments.admin.match',$payment),['client_id'=>$quote->client_id,
            'payment_concept'=>'Nacionalidad Española','note'=>'Pago verificado'])->assertRedirect()->assertSessionHasNoErrors();
        $this->get(route('quick-payments.admin.index'))->assertOk()->assertSee('Aplicar al presupuesto')->assertSee($quote->quote_number);
        $this->post(route('quick-payments.admin.quote',$payment),['quote_id'=>$quote->id])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame(220301,$quote->fresh()->balanceCents()); $this->assertDatabaseCount('facturas',1); $this->assertDatabaseCount('compras',1);
        $this->get(route('quick-payments.admin.index'))->assertOk()->assertSee('Aplicado al presupuesto '.$quote->quote_number);
    }

    public function test_quick_payment_cannot_be_applied_to_the_wrong_client_or_another_quote_twice(): void
    {
        $person=$this->person(); $one=$this->quote($person); $two=$this->quote($person); $this->send($one); $this->send($two);
        $other=$this->quote($this->person(['email'=>'other@example.test'])); $this->send($other);
        $payment=$this->quickPayment(); $this->actingAs($this->admin());
        $input=['client_id'=>$person->id,'quote_id'=>$other->id,'payment_concept'=>'Nacionalidad Española','note'=>'Verificado'];
        $this->post(route('quick-payments.admin.match',$payment),$input)->assertSessionHasErrors('quote_id');
        $this->assertDatabaseCount('facturas',0); $this->assertDatabaseCount('compras',0); $this->assertNull($payment->fresh()->matched_client_id);
        $input['quote_id']=$one->id;
        $this->post(route('quick-payments.admin.match',$payment),$input)->assertRedirect()->assertSessionHasNoErrors();
        $this->post(route('quick-payments.admin.quote',$payment),['quote_id'=>$two->id])->assertSessionHasErrors('quote_id');
        $this->assertSame(199,$one->fresh()->paidCents()); $this->assertSame(0,$two->fresh()->paidCents());
        $this->assertDatabaseCount('facturas',1); $this->assertDatabaseCount('compras',1);
    }

    public function test_quick_payment_cannot_exceed_balance_or_be_applied_while_another_payment_is_pending(): void
    {
        $quote=$this->quote(); $delivery=$this->send($quote); $payment=$this->quickPayment(220501); $this->actingAs($this->admin());
        $input=['client_id'=>$quote->client_id,'quote_id'=>$quote->id,'payment_concept'=>'Servicio','note'=>'Verificado'];
        $this->post(route('quick-payments.admin.match',$payment),$input)->assertSessionHasErrors('quote_id');
        $this->assertDatabaseCount('compras',0); $this->assertDatabaseCount('facturas',0);
        $payment->update(['amount_minor'=>199]);
        $quote->paymentOrders()->create(['uuid'=>(string)Str::uuid(),'user_id'=>$quote->client_id,'active_quote_id'=>$quote->id,
            'revision'=>1,'amount'=>'2205.00','currency'=>'EUR','stripe_mode'=>'live','status'=>'pending','snapshot'=>$delivery->snapshot]);
        $this->post(route('quick-payments.admin.match',$payment),$input)->assertSessionHasErrors('quote_id');
        $this->assertSame(0,$quote->fresh()->paidCents()); $this->assertDatabaseCount('compras',0);
    }

    public function test_an_external_reference_already_present_on_another_receipt_needs_reconciliation(): void
    {
        $quote=$this->quote(); $this->send($quote);
        \App\Models\Factura::create(['id_cliente'=>$quote->client_id,'hash_factura'=>'existing-receipt','met'=>'paypal','idcharge'=>'external-123']);
        $input=['amount'=>'500.00','method'=>'paypal','reference'=>'EXTERNAL-123','paid_on'=>'2026-12-01','confirmed'=>'1'];
        $this->actingAs($this->admin())->post(route('crm.quotes.external-payment',$quote),$input)->assertSessionHasErrors('reference');
        $this->assertSame(0,$quote->fresh()->paidCents()); $this->assertDatabaseCount('compras',0);
    }

    public function test_an_external_payment_can_settle_the_quote_without_sending_a_receipt_automatically(): void
    {
        $quote=$this->quote(); $this->send($quote);
        $input=['amount'=>'2205.00','method'=>'cash','reference'=>'REC-003','paid_on'=>'2026-12-01','confirmed'=>'1'];
        $this->actingAs($this->admin())->post(route('crm.quotes.external-payment',$quote),$input)->assertRedirect();
        $this->assertSame('paid',$quote->fresh()->status); $this->assertSame(0,$quote->fresh()->balanceCents());
        $this->artisan('quotes:reconcile-payments')->assertExitCode(0); Queue::assertNotPushed(SendCrmQuoteReceipt::class);
        $this->actingAs($quote->client)->get(route('quotes.client.show',$quote))->assertOk()->assertSee('Pago confirmado');
    }

    public function test_a_payment_received_during_quote_validity_can_be_registered_after_expiry(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-11-28T15:00:00Z'));
        $quote=$this->quote(); $quote->update(['valid_until'=>'2026-11-30']); $this->send($quote);
        Carbon::setTestNow(Carbon::parse('2026-12-01T15:00:00Z'));
        $input=['amount'=>'500.00','method'=>'transfer','reference'=>'ON-TIME','paid_on'=>'2026-11-30','confirmed'=>'1'];
        $this->actingAs($this->admin())->post(route('crm.quotes.external-payment',$quote),$input)->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame('partially_paid',$quote->fresh()->status); $this->assertSame(170500,$quote->fresh()->balanceCents());
    }

    public function test_a_first_external_payment_received_after_quote_expiry_requires_review(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-11-28T15:00:00Z'));
        $quote=$this->quote(); $quote->update(['valid_until'=>'2026-11-30']); $this->send($quote);
        Carbon::setTestNow(Carbon::parse('2026-12-01T15:00:00Z'));
        $input=['amount'=>'500.00','method'=>'transfer','reference'=>'AFTER-EXPIRY','paid_on'=>'2026-12-01','confirmed'=>'1'];
        $this->actingAs($this->admin())->post(route('crm.quotes.external-payment',$quote),$input)->assertSessionHasErrors('payment');
        $this->assertSame(0,$quote->fresh()->paidCents());
    }

    public function test_balance_reminders_are_sent_every_thirty_days_and_stop_when_the_balance_is_paid(): void
    {
        $quote=$this->quote(); $this->send($quote); $this->abono($quote,'1102.50');
        $followup=$quote->fresh()->balanceFollowup;
        $this->assertTrue($followup->due_at->equalTo(now()->addDays(30)));
        Carbon::setTestNow(now()->addDays(29)); $this->artisan('followups:quote-balances')->assertExitCode(0);
        $this->assertSame(0,\App\Models\CommunicationMessage::where('kind','balance_reminder')->count());
        Carbon::setTestNow(now()->addDay()); $this->artisan('followups:quote-balances',['--dry-run'=>true])->assertExitCode(0);
        $this->assertSame(0,\App\Models\CommunicationMessage::where('kind','balance_reminder')->count());
        $this->artisan('followups:quote-balances')->assertExitCode(0);
        $message=\App\Models\CommunicationMessage::where('kind','balance_reminder')->sole();
        $this->assertSame('sent',$message->status); $this->assertStringContainsString('1.102,50 EUR',$message->body);
        $html=app(\Illuminate\Mail\MailManager::class)->mailer('array')->getSymfonyTransport()->messages()->last()->getOriginalMessage()->getHtmlBody();
        $this->assertStringContainsString('Consultar y pagar mi saldo',$html);
        $this->assertStringContainsString('Dejar de recibir estos correos',$html);
        $this->assertTrue($followup->fresh()->due_at->equalTo(now()->addDays(30)));
        $this->artisan('followups:quote-balances')->assertExitCode(0);
        $this->assertSame(1,\App\Models\CommunicationMessage::where('kind','balance_reminder')->count());
        Carbon::setTestNow(now()->addDays(30)); $this->artisan('followups:quote-balances')->assertExitCode(0);
        $this->assertSame(2,\App\Models\CommunicationMessage::where('kind','balance_reminder')->count());
        $this->abono($quote,'1102.50'); $this->assertSame('stopped',$followup->fresh()->status);
        Carbon::setTestNow(now()->addDays(31)); $this->artisan('followups:quote-balances')->assertExitCode(0);
        $this->assertSame(2,\App\Models\CommunicationMessage::where('kind','balance_reminder')->count());
    }

    public function test_a_backdated_external_payment_is_due_from_the_payment_date(): void
    {
        $quote=$this->quote(); $this->send($quote);
        $input=['amount'=>'500.30','method'=>'transfer','reference'=>'OLD-123','paid_on'=>'2026-10-30','confirmed'=>'1'];
        $this->actingAs($this->admin())->post(route('crm.quotes.external-payment',$quote),$input)->assertRedirect();
        $this->assertTrue($quote->fresh()->balanceFollowup->due_at->isPast());
        $this->artisan('followups:quote-balances')->assertExitCode(0);
        $message=\App\Models\CommunicationMessage::where('kind','balance_reminder')->sole();
        $this->assertSame('sent',$message->status); $this->assertStringContainsString('1.704,70 EUR',$message->body);
    }

    public function test_balance_reminders_respect_an_earlier_opt_out_even_after_a_later_expression_of_interest(): void
    {
        $quote=$this->quote(); $this->send($quote); $this->abono($quote,'1102.50');
        $thread=app(\App\Services\CommunicationService::class)->emailThread($quote->client);
        $thread->messages()->create(['source_key'=>hash('sha256','old-opt-out'),'direction'=>'in','kind'=>'quote_response',
            'status'=>'received','body'=>'No quiero recibir más correos.','recipients'=>[],'quote_id'=>$quote->id,'classification'=>'unsubscribe']);
        $quote->profile->update(['response_kind'=>'interested']);
        Carbon::setTestNow(now()->addDays(30)); $this->artisan('followups:quote-balances')->assertExitCode(0);
        $this->assertSame('opt_out',$quote->fresh()->balanceFollowup->stop_reason);
        $this->assertSame(0,\App\Models\CommunicationMessage::where('kind','balance_reminder')->count());
    }

    public function test_balance_reminders_wait_for_a_new_unclassified_response_before_sending(): void
    {
        $quote=$this->quote(); $this->send($quote); $this->abono($quote,'1102.50');
        Carbon::setTestNow(now()->addDays(30));
        $thread=app(\App\Services\CommunicationService::class)->emailThread($quote->client);
        $message=$thread->messages()->create(['source_key'=>hash('sha256','pending-response'),'direction'=>'in','kind'=>'quote_response',
            'status'=>'received','body'=>'No deseo recibir más correos.','recipients'=>[],'quote_id'=>$quote->id,'received_at'=>now()]);
        $this->artisan('followups:quote-balances')->assertExitCode(0);
        $this->assertSame('scheduled',$quote->fresh()->balanceFollowup->status);
        $message->update(['classification'=>'unsubscribe']);
        $this->artisan('followups:quote-balances')->assertExitCode(0);
        $this->assertSame('opt_out',$quote->fresh()->balanceFollowup->stop_reason);
        $this->assertSame(0,\App\Models\CommunicationMessage::where('kind','balance_reminder')->count());
    }

    public function test_balance_reminder_stops_for_suppressed_email_and_can_be_manually_stopped(): void
    {
        $quote=$this->quote(); $this->send($quote); $this->abono($quote,'1102.50');
        EmailSuppression::create(['email'=>$quote->client->email,'reason'=>'hard_bounce','blocked_at'=>now()]);
        Carbon::setTestNow(now()->addDays(30)); $this->artisan('followups:quote-balances')->assertExitCode(0);
        $this->assertSame('email_blocked',$quote->fresh()->balanceFollowup->stop_reason);

        $other=$this->quote($this->person(['email'=>'other@example.test'])); $this->send($other); $this->abono($other,'1102.50');
        $this->actingAs($this->admin())->post(route('crm.quotes.stop-balance-followups',$other))->assertRedirect();
        $this->assertSame('manual',$other->fresh()->balanceFollowup->stop_reason);
        Carbon::setTestNow(now()->addDays(30)); $this->artisan('followups:quote-balances')->assertExitCode(0);
        $this->assertSame(0,\App\Models\CommunicationMessage::where('kind','balance_reminder')->count());
    }

    public function test_an_unconfirmed_reminder_is_held_for_review_and_is_not_resent(): void
    {
        $quote=$this->quote(); $this->send($quote); $this->abono($quote,'1102.50');
        $this->partialMock(\App\Services\CommunicationService::class,fn ($mock)=>$mock->shouldReceive('send')->once()->andReturnUsing(function ($message) {
            $message->update(['status'=>'uncertain']); return 'uncertain';
        }));
        Carbon::setTestNow(now()->addDays(30)); $this->artisan('followups:quote-balances')->assertExitCode(0);
        $this->assertSame('review',$quote->fresh()->balanceFollowup->status);
        $this->artisan('followups:quote-balances')->assertExitCode(0);
        $this->artisan('communications:process')->assertExitCode(0);
        $this->assertSame(1,\App\Models\CommunicationMessage::where('kind','balance_reminder')->count());
    }

    public function test_a_new_payment_cancels_a_held_reminder_and_recalculates_its_due_date(): void
    {
        $quote=$this->quote(); $delivery=$this->send($quote); $this->abono($quote,'1102.50');
        Carbon::setTestNow(now()->addDays(30));
        $thread=app(\App\Services\CommunicationService::class)->emailThread($quote->client);
        $message=$thread->messages()->create(['source_key'=>hash('sha256','held-reminder'),'direction'=>'out','kind'=>'balance_reminder',
            'status'=>'held','body'=>'Saldo anterior.','recipients'=>[$quote->client->email],'quote_id'=>$quote->id,'quote_delivery_id'=>$delivery->id]);
        $quote->balanceFollowup->update(['status'=>'processing','message_id'=>$message->id]);
        $input=['amount'=>'100.00','method'=>'transfer','reference'=>'BANK-NEW','paid_on'=>now('America/Caracas')->toDateString(),'confirmed'=>'1'];
        $this->actingAs($this->admin())->post(route('crm.quotes.external-payment',$quote),$input)->assertRedirect();
        $this->assertSame('cancelled',$message->fresh()->status);
        $this->assertSame('scheduled',$quote->fresh()->balanceFollowup->status);
        $this->artisan('communications:process')->assertExitCode(0);
        $this->assertSame('cancelled',$message->fresh()->status);
        $this->assertSame(100250,$quote->fresh()->balanceCents());
    }

    public function test_migration_schedules_existing_partial_balances_from_their_latest_payment(): void
    {
        $quote=$this->quote(); $this->send($quote); $this->abono($quote,'1102.50');
        Schema::dropIfExists('crm_quote_balance_followups');
        Carbon::setTestNow(now()->addDays(45));
        (require database_path('migrations/2026_12_15_130000_create_quote_balance_followups.php'))->up();
        $this->assertTrue($quote->fresh()->balanceFollowup->due_at->isPast());
        $this->assertSame(0,\App\Models\CommunicationMessage::where('kind','balance_reminder')->count());
        $this->artisan('followups:quote-balances')->assertExitCode(0);
        $this->assertSame(1,\App\Models\CommunicationMessage::where('kind','balance_reminder')->where('status','sent')->count());
    }

    public function test_a_quote_is_created_from_service_selection_without_a_manual_description(): void
    {
        $person=$this->person(); $this->actingAs($this->admin());
        $this->get(route('crm.quotes.create'))->assertOk()->assertSee('qw-service-card')->assertSee('name="servicio_id"',false)
            ->assertDontSee('name="description"',false)->assertDontSee('name="items[0][description]"',false);
        $this->post(route('crm.quotes.store'),['client_id'=>$person->id,'servicio_id'=>$this->service->id])->assertRedirect();
        $quote=CrmQuote::sole(); $this->assertSame('2205.00',$quote->total); $this->assertNull($quote->description);
        $this->assertSame(config('crm_quote_approved.spain.item_description'),$quote->items->sole()->description);
        $this->assertSame(config('crm_quote_approved.spain.email_body'),$quote->profile->content['email_body']);
    }

    public function test_the_portugal_template_and_approved_email_are_loaded_with_seven_days_from_sending(): void
    {
        $person=$this->person(); $this->actingAs($this->admin());
        $audit=Servicio::where('nombre','Auditoría de Expedientes')->first();
        $this->post(route('crm.quotes.store'),['client_id'=>$person->id,'servicio_id'=>$audit->id])->assertRedirect();
        $quote=CrmQuote::sole(); $this->assertSame('599.00',$quote->total); $this->assertNull($quote->valid_until);
        $this->assertSame(config('crm_quote_approved.portugal.email_body'),$quote->profile->content['email_body']);
        $this->assertSame('audit_portugal',$quote->profile->content['layout']);
        Carbon::setTestNow(now()->addDays(2)); $delivery=$this->send($quote);
        $this->assertSame(now('America/Caracas')->addDays(7)->toDateString(),$quote->fresh()->valid_until->toDateString());
        $message=app(\Illuminate\Mail\MailManager::class)->mailer('array')->getSymfonyTransport()->messages()->last()->getOriginalMessage();
        $this->assertSame(config('crm_quote_approved.portugal.email_subject').' ['.$delivery->snapshot['number'].']',$message->getSubject());
        $this->assertStringContainsString('Dictamen de Evaluación Crítica Estratégica',$message->getHtmlBody());
        $this->assertStringContainsString('Conservatória',$message->getHtmlBody());
        $this->assertStringNotContainsString('Fase II',$delivery->snapshot['content']['conditions']);
    }

    public function test_twenty_percent_abonos_have_separate_receipts_and_finish_only_at_the_full_total(): void
    {
        $nationality=Servicio::create(['nombre'=>'Nacionalidad Española','id_hubspot'=>'nationality','precio'=>6000]);
        $quote=$this->quote(); $quote->update(['servicio_id'=>$nationality->id,'subtotal'=>6000,'total'=>6000]); $this->send($quote);
        for($number=1;$number<=5;$number++) {
            $order=$this->abono($quote,'1200.00');
            $this->assertSame($number,$order->payment_summary['number']);
            $this->assertSame(600000-$number*120000,$order->payment_summary['balance_cents']);
            $this->assertSame($number<5?'partially_paid':'paid',$quote->fresh()->status);
            $this->assertSame($number*120000,$quote->fresh()->paidCents());
            $this->assertNull($quote->fresh()->activePaymentOrder);
        }
        $this->assertDatabaseCount('compras',5); $this->assertDatabaseCount('facturas',5);
        Queue::assertPushed(SendCrmQuoteReceipt::class,5);
        $this->assertSame(0,$quote->fresh()->balanceCents()); $this->assertSame('paid',$quote->fresh()->profile->stop_reason);
        $lastId=$order->id;
        $this->mock(CrmQuotePdf::class)->shouldReceive('receipt')->twice()->with(\Mockery::on(fn ($paid)=>$paid->id===$lastId))->andReturn('%PDF-1.4 last payment');
        $this->actingAs($quote->client)->get(route('quotes.client.receipt',$quote))->assertOk();
        $this->actingAs($this->admin())->get(route('crm.quotes.receipt',$quote))->assertOk();
    }

    public function test_quote_payment_tiers_use_full_payment_below_two_thousand_and_exact_deposit_boundaries(): void
    {
        $checkout=app(CrmQuoteCheckout::class);
        $quote=$this->quote();
        $other=Servicio::create(['nombre'=>'Otro servicio','id_hubspot'=>'other-service','precio'=>2000]);
        $quote->update(['servicio_id'=>$other->id]);

        $quote->update(['total'=>1999.99]);
        $progress=$checkout->progress($quote->fresh());
        $this->assertFalse($progress['installment_allowed']);
        $this->assertSame(199999,$progress['minimum_cents']);
        $this->send($quote->fresh());
        $this->actingAs($quote->client)->postJson(route('quotes.client.intent',$quote),[
            'payment_option'=>'installment','installment_amount'=>'1999.99','payment_key'=>(string)Str::uuid(),
        ])->assertUnprocessable();
        $this->assertDatabaseCount('crm_quote_payment_orders',0);

        foreach ([[2000.00,100000],[5999.99,300000],[6000.00,120000]] as [$total,$minimum]) {
            $quote->update(['total'=>$total]);
            $progress=$checkout->progress($quote->fresh());
            $this->assertTrue($progress['installment_allowed']);
            $this->assertSame($minimum,$progress['minimum_cents']);
        }
    }

    public function test_service_deposits_match_email_checkout_and_server_validation(): void
    {
        $person=$this->person();
        foreach ([
            ['Auditoría de Nacionalidad Portuguesa',8000,100,800000],
            ['Estrategia Administrativa',2205,50,110250],
            ['Estrategia Judicial',8000,50,400000],
            ['Nacionalidades',1500,20,30000],
        ] as [$name,$total,$percent,$minimum]) {
            $service=Servicio::create(['nombre'=>$name,'id_hubspot'=>Str::slug($name),'precio'=>$total]);
            $quote=$this->quote($person); $quote->update(['servicio_id'=>$service->id,'subtotal'=>$total,'total'=>$total]);
            // Editable copy must not decide the financial rule.
            $content=$quote->profile->content; $content['service_name']='Propuesta personalizada';
            $quote->profile->update(['content'=>$content]);
            $delivery=$this->send($quote->fresh());
            $progress=app(CrmQuoteCheckout::class)->progress($quote->fresh());
            $this->assertSame($percent,$progress['initial_percent']);
            $this->assertSame($minimum,$progress['minimum_cents']);
            $message=app(\Illuminate\Mail\MailManager::class)->mailer('array')->getSymfonyTransport()->messages()->last()->getOriginalMessage();
            foreach ([$message->getHtmlBody(),$message->getTextBody()] as $body) {
                $this->assertStringContainsString($percent.' %',$body);
                $this->assertStringContainsString(format_money($minimum/100,2,',','.').' EUR',$body);
                if($total===2205)$this->assertStringNotContainsString('441,00 EUR',$body);
            }
            $this->get(route('quotes.public.pay',$delivery->token))->assertOk()->assertSee($percent.' %');
            $this->postJson(route('quotes.public.intent',$delivery->token),['payment_option'=>'installment',
                'installment_amount'=>\App\Support\QuoteMoney::decimal($minimum-1),'payment_key'=>(string)Str::uuid()])->assertUnprocessable();
            $this->postJson(route('quotes.public.intent',$delivery->token),[
                'payment_option'=>$percent===100?'full':'installment',
                'installment_amount'=>\App\Support\QuoteMoney::decimal($minimum),'payment_key'=>(string)Str::uuid(),
            ])->assertOk()->assertJsonPath('amount',\App\Support\QuoteMoney::decimal($minimum));
        }
        $this->assertSame(110251,app(\App\Services\CrmQuotePaymentPolicy::class)->terms('2205.01','Estrategia Judicial')['minimum_cents']);
    }

    public function test_new_quotes_are_eur_only_and_legacy_quotes_keep_their_recorded_currency(): void
    {
        $person=$this->person(); $this->actingAs($this->admin());
        $payload=$this->payload($person); $payload['currency']='USD';
        $this->post(route('crm.quotes.store'),$payload)->assertSessionHasErrors('currency');
        $this->assertDatabaseCount('crm_quotes',0);

        $legacy=$this->quote($person); $legacy->update(['currency'=>'USD']);
        $this->put(route('crm.quotes.update',$legacy),$this->payload($person))->assertConflict();
        $this->assertSame('USD',$legacy->fresh()->currency);
        $this->get(route('crm.quotes.edit',$legacy))->assertConflict();
    }

    public function test_an_unpaid_legacy_installment_below_the_new_minimum_cannot_be_resumed(): void
    {
        $quote=$this->quote(); $delivery=$this->send($quote);
        $quote->paymentOrders()->create(['uuid'=>(string)Str::uuid(),'user_id'=>$quote->client_id,
            'active_quote_id'=>$quote->id,'checkout_key'=>(string)Str::uuid(),'sequence'=>1,'revision'=>1,
            'amount'=>'441.00','currency'=>'EUR','status'=>'pending','stripe_mode'=>'test',
            'snapshot'=>$delivery->snapshot,'payment_started_at'=>now(),'payment_intent_id'=>'pi_legacy_under_minimum']);

        $this->actingAs($quote->client)->postJson(route('quotes.client.intent',$quote),[
            'payment_option'=>'installment','installment_amount'=>'1102.50','payment_key'=>(string)Str::uuid(),
        ])->assertUnprocessable()->assertJsonValidationErrors('payment');
        $this->assertSame([],$this->stripe->creates);
    }

    public function test_a_greater_abono_leaves_a_final_balance_under_twenty_percent_payable_in_full(): void
    {
        $quote=$this->quote(); $this->send($quote); $first=$this->abono($quote,'2000.00');
        $this->assertSame('partially_paid',$quote->fresh()->status); $this->assertSame(20500,$quote->fresh()->balanceCents());
        $this->assertSame(20500,app(CrmQuoteCheckout::class)->progress($quote->fresh())['minimum_cents']);
        $this->actingAs($quote->client)->get(route('quotes.client.show',$quote))->assertOk()->assertSee('Saldo pendiente')->assertSee('205 EUR');
        $this->abono($quote,'205.00');
        $this->assertSame('paid',$quote->fresh()->status); $this->assertDatabaseCount('facturas',2);
        $this->actingAs($this->admin())->get(route('crm.quotes.show',$quote))->assertOk()->assertSee('Abonos y comprobantes');
        $html=view('crm.quotes.receipt',['order'=>$first,'quote'=>$quote->fresh()])->render();
        $this->assertStringContainsString('205 EUR',$html); $this->assertStringContainsString('2.000 EUR',$html);
    }

    #[DataProvider('invalidInstallments')]
    public function test_invalid_abonos_are_rejected_before_any_order_or_charge(string $amount): void
    {
        $quote=$this->quote(); $this->send($quote);
        $this->actingAs($quote->client)->postJson(route('quotes.client.intent',$quote),['payment_option'=>'installment',
            'installment_amount'=>$amount,'payment_key'=>(string)Str::uuid()])->assertUnprocessable();
        $this->assertDatabaseCount('crm_quote_payment_orders',0); $this->assertSame([],$this->stripe->creates);
    }
    public static function invalidInstallments(): array { return [['440.99'],['2205.01'],['2204.99'],['-441'],['1e3'],['1102.49'],['441,00']]; }

    public function test_replaying_a_confirmed_abono_does_not_create_the_next_payment(): void
    {
        $quote=$this->quote(); $this->send($quote); $key=(string)Str::uuid(); $order=$this->abono($quote,'1102.50',$key);
        $response=app(CrmQuoteCheckout::class)->begin($quote->fresh(),$quote->client,['payment_option'=>'installment','installment_amount'=>'1102.50','payment_key'=>$key]);
        $this->assertFalse($response['paid']); $this->assertTrue($response['payment_confirmed']);
        $this->assertSame($order->uuid,$response['payment_reference']); $this->assertDatabaseCount('crm_quote_payment_orders',1);
        $this->assertCount(1,$this->stripe->creates);
        $this->webhook($this->stripe->intents[$order->payment_intent_id])->assertOk(); $this->assertDatabaseCount('compras',1);
    }

    public function test_a_paid_abono_stops_sales_followups_and_keeps_the_original_terms_after_expiry(): void
    {
        $quote=$this->quote(); $this->send($quote); $this->abono($quote,'1102.50');
        $this->assertSame('partial_payment',$quote->fresh()->profile->stop_reason);
        Carbon::setTestNow(now()->addMonths(4)); $this->artisan('followups:crm-quotes')->assertExitCode(0);
        $this->assertDatabaseCount('crm_quote_deliveries',1);
        $this->actingAs($quote->client)->get(route('quotes.client.show',$quote))->assertOk()->assertSee('id="quote-pay-now"',false);
        $this->postJson(route('quotes.client.intent',$quote),['payment_option'=>'full','payment_key'=>(string)Str::uuid()])->assertOk()->assertJsonPath('amount','1102.50');
    }

    public function test_changing_an_unpaid_amount_cancels_only_that_intent_and_then_creates_a_new_one(): void
    {
        $quote=$this->quote(); $this->send($quote); $checkout=app(CrmQuoteCheckout::class);
        $checkout->begin($quote,$quote->client,['payment_option'=>'installment','installment_amount'=>'1102.50','payment_key'=>(string)Str::uuid()]);
        $old=$quote->fresh()->activePaymentOrder;
        $this->actingAs($quote->client)->postJson(route('quotes.client.cancel-payment',$quote))->assertOk()->assertJsonPath('payment_status','canceled');
        $this->assertSame('canceled',$old->fresh()->status); $this->assertDatabaseCount('compras',0); $this->assertCount(1,$this->stripe->cancels);
        $this->postJson(route('quotes.client.intent',$quote),['payment_option'=>'installment','installment_amount'=>'1200.00','payment_key'=>(string)Str::uuid()])->assertOk()->assertJsonPath('amount','1200.00');
        $this->assertDatabaseCount('crm_quote_payment_orders',2); $this->assertSame(120000,$this->stripe->creates[1]['payload']['amount']);
    }

    public function test_a_processing_payment_cannot_be_replaced_with_another_charge(): void
    {
        $quote=$this->quote(); $this->send($quote); $checkout=app(CrmQuoteCheckout::class);
        $checkout->begin($quote,$quote->client); $order=$quote->fresh()->activePaymentOrder;
        $this->stripe->intents[$order->payment_intent_id]['status']='processing';
        $this->actingAs($quote->client)->postJson(route('quotes.client.cancel-payment',$quote))->assertUnprocessable();
        $this->assertSame($order->id,$quote->fresh()->activePaymentOrder->id); $this->assertSame([],$this->stripe->cancels);
        $this->assertDatabaseCount('crm_quote_payment_orders',1);
    }

    public function test_a_payment_confirmed_while_changing_amount_is_recorded_without_cancellation(): void
    {
        $quote=$this->quote(); $this->send($quote); $intent=$this->succeeded($quote);
        $this->stripe->intents[$intent['id']]=$intent;
        $this->actingAs($quote->client)->postJson(route('quotes.client.cancel-payment',$quote))->assertOk()->assertJsonPath('paid',true);
        $this->assertDatabaseCount('compras',1); $this->assertSame([],$this->stripe->cancels);
    }

    public function test_a_client_cannot_cancel_or_download_receipts_for_another_account(): void
    {
        $quote=$this->quote(); $this->send($quote); $order=$this->abono($quote,'1102.50');
        $this->actingAs($this->person(['email'=>'different@example.test']));
        $this->postJson(route('quotes.client.cancel-payment',$quote))->assertNotFound();
        $this->get(route('quotes.client.receipt',['quote'=>$quote,'payment'=>$order->id]))->assertNotFound();
    }

    public function test_receipts_are_scoped_to_their_quote_even_for_the_same_account(): void
    {
        $person=$this->person(); $one=$this->quote($person); $two=$this->quote($person); $this->send($one); $this->send($two);
        $first=$this->abono($one,'1102.50'); $second=$this->abono($two,'1102.50');
        $this->actingAs($person)->get(route('quotes.client.receipt',['quote'=>$one,'payment'=>$first->id]))->assertOk();
        $this->get(route('quotes.client.receipt',['quote'=>$one,'payment'=>$second->id]))->assertNotFound();
        $this->getJson(route('quotes.client.complete',['quote'=>$one,'payment_reference'=>$second->uuid]))->assertNotFound();
    }

    public function test_a_new_amount_does_not_replace_an_existing_unpaid_abono(): void
    {
        $quote=$this->quote(); $this->send($quote); $this->actingAs($quote->client);
        $this->postJson(route('quotes.client.intent',$quote),['payment_option'=>'installment','installment_amount'=>'1102.50','payment_key'=>(string)Str::uuid()])->assertOk();
        $this->postJson(route('quotes.client.intent',$quote),['payment_option'=>'installment','installment_amount'=>'1200.00','payment_key'=>(string)Str::uuid()])->assertUnprocessable();
        $this->assertDatabaseCount('crm_quote_payment_orders',1); $this->assertCount(1,$this->stripe->creates);
    }

    public function test_reconciliation_confirms_the_correct_second_installment_when_the_browser_is_closed(): void
    {
        $quote=$this->quote(); $this->send($quote); $this->abono($quote,'1102.50');
        app(CrmQuoteCheckout::class)->begin($quote->fresh(),$quote->client,['payment_option'=>'full','payment_key'=>(string)Str::uuid()]);
        $order=$quote->fresh()->activePaymentOrder;
        $this->stripe->intents[$order->payment_intent_id]['status']='succeeded';
        $this->stripe->intents[$order->payment_intent_id]['amount_received']=110250;
        $this->artisan('quotes:reconcile-payments')->assertExitCode(0); $this->artisan('quotes:reconcile-payments')->assertExitCode(0);
        $this->assertSame('paid',$quote->fresh()->status); $this->assertDatabaseCount('compras',2); $this->assertDatabaseCount('facturas',2);
    }

    public function test_all_selection_applies_to_the_entire_import_and_not_just_the_visible_page(): void
    {
        $this->actingAs($this->admin()); $payload=$this->batchPayload();
        $payload['recipient_text']=implode("\n",array_map(fn ($i)=>'person'.$i.'@example.test',range(1,120)));
        $this->post(route('crm.quote-batches.store'),$payload)->assertRedirect(); $batch=CrmQuoteBatch::sole();
        $this->postJson(route('crm.quote-batches.selection',$batch),['mode'=>'none'])->assertOk()->assertJsonPath('selected_count',0);
        $this->postJson(route('crm.quote-batches.selection',$batch),['mode'=>'page','selection_action'=>'all'])->assertOk()->assertJsonPath('selected_count',120);
        $this->assertSame(120,$batch->recipients()->where('selected',true)->count());
    }

    public function test_only_selected_recipients_are_sent_and_omissions_are_not_reported_as_failures(): void
    {
        $this->actingAs($this->admin()); $this->post(route('crm.quote-batches.store'),$this->batchPayload()); $batch=CrmQuoteBatch::sole();
        $ids=$batch->recipients()->orderBy('id')->pluck('id')->all();
        $this->post(route('crm.quote-batches.confirm',$batch),['mode'=>'page','page_ids'=>$ids,'recipient_ids'=>[$ids[1]]])->assertRedirect();
        $this->assertSame('not_selected',$batch->recipients()->find($ids[0])->status);
        $this->artisan('quotes:send-batches')->assertExitCode(0);
        $this->assertDatabaseCount('crm_quotes',1); $this->assertSame('two@example.test',CrmQuoteDelivery::sole()->recipient_email);
        $this->assertSame('completed',$batch->fresh()->status);
    }

    public function test_recipient_selection_cannot_include_an_invalid_row_or_another_batch(): void
    {
        $this->actingAs($this->admin()); $payload=$this->batchPayload(); $payload['recipient_text'].="\nInvalid,bad-email";
        $this->post(route('crm.quote-batches.store'),$payload); $one=CrmQuoteBatch::first();
        $payload['uuid']=(string)Str::uuid(); $this->post(route('crm.quote-batches.store'),$payload); $two=CrmQuoteBatch::orderByDesc('id')->first();
        foreach ([$one->recipients()->where('status','invalid')->value('id'),$two->recipients()->where('status','eligible')->value('id')] as $id) {
            $this->postJson(route('crm.quote-batches.selection',$one),['mode'=>'page','page_ids'=>[$id],'recipient_ids'=>[$id]])->assertUnprocessable();
        }
        $this->assertDatabaseCount('app_mail_logs',0);
    }
}

class FakeCrmQuoteStripeGateway extends CrmQuoteStripeGateway
{
    public array $creates=[];
    public array $intents=[];
    public array $cancels=[];
    public bool $loseFirst=false;
    public bool $loseCancelResponse=false;
    public $onCreate=null;

    public function create(array $payload,string $key): array
    {
        $this->creates[]=['payload'=>$payload,'key'=>$key];
        $id='pi_quote'.substr(hash('sha256',$key),0,16);
        $intent=$this->intents[$id] ??= $payload+['id'=>$id,'object'=>'payment_intent','status'=>'requires_payment_method','client_secret'=>$id.'_secret_test','livemode'=>false];
        if ($this->onCreate) ($this->onCreate)($intent);
        if ($this->loseFirst && count($this->creates)===1) throw new \RuntimeException('Response lost');
        return $intent;
    }
    public function retrieve(string $id): array { return $this->intents[$id]; }
    public function cancel(string $id,string $key): array
    {
        $this->cancels[]=['id'=>$id,'key'=>$key];
        if (in_array($this->intents[$id]['status'],['succeeded','processing'],true)) throw new \RuntimeException('Not cancelable');
        $canceled=$this->intents[$id]=array_replace($this->intents[$id],['status'=>'canceled']);
        if ($this->loseCancelResponse) throw new \RuntimeException('Cancellation response lost');
        return $canceled;
    }
}
