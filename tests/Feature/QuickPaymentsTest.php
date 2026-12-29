<?php
namespace Tests\Feature;
use App\Models\{QuickPayment,User};
use App\Services\{QuickPaymentCheckout,QuickPaymentStripeGateway};
use App\Mail\QuickPaymentReceived;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\{Bus,DB,Schema,Http,Mail};
use Spatie\Permission\Models\{Permission,Role};
use Tests\TestCase;
class QuickPaymentsTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        // Payment fixtures intentionally use reserved email domains; anti-spam rules have their own tests.
        config(['registration_security.blocked_email_terms' => [], 'registration_security.blocked_email_domains' => []]);
        config(['database.default'=>'sqlite','database.connections.sqlite.database'=>':memory:','cache.default'=>'array','session.driver'=>'array',
            'services.stripe.secret'=>'sk_test_fixture','services.stripe.quick_payment_webhook_secret'=>'whsec_test','app.key'=>'base64:'.base64_encode(str_repeat('q',32))]);
        DB::purge('sqlite');Http::preventStrayRequests();Mail::fake();
        $this->mock(\App\Services\QuickPaymentAccounting::class)->shouldReceive('enrich')
            ->andReturnUsing(fn (QuickPayment $payment) => $payment);
        Schema::create('users',function(Blueprint $t):void{$t->id();$t->string('name');$t->string('email');$t->string('password')->nullable();$t->timestamps();});
        require_once database_path('migrations/2021_03_08_173429_create_permission_tables.php');(new \CreatePermissionTables)->up();
        (require database_path('migrations/2026_12_14_100000_create_quick_payments_table.php'))->up();
        (require database_path('migrations/2026_12_14_110000_add_invoice_details_to_quick_payments.php'))->up();
        (require database_path('migrations/2026_12_24_090000_add_beneficiary_details_to_quick_payments.php'))->up();
        Schema::create('facturas',function(Blueprint $t):void {
            $t->id();$t->unsignedBigInteger('id_cliente')->nullable();$t->string('hash_factura');$t->string('met');$t->string('idcharge')->nullable();$t->string('idcus')->nullable();$t->timestamps();
        });
        Schema::create('compras',function(Blueprint $t):void {
            $t->id();$t->unsignedBigInteger('id_user');$t->unsignedBigInteger('servicio_id')->nullable();$t->string('source')->nullable();$t->string('servicio_hs_id');
            $t->text('descripcion')->nullable();$t->integer('pagado')->default(0);$t->decimal('monto',12,2);$t->string('hash_factura')->nullable();
            $t->decimal('montooriginal',12,2)->nullable();$t->integer('porcentajedescuento')->nullable();$t->unsignedBigInteger('deal_id')->nullable();$t->integer('phasenum')->nullable();$t->json('metadata')->nullable();$t->timestamp('paid_at')->nullable();$t->timestamps();
        });
        Permission::findOrCreate('admin.payments');Role::findOrCreate('Administrador')->givePermissionTo('admin.payments');Role::findOrCreate('Cliente');Role::findOrCreate('Empleado');
    }
    private function actor(string $role): User
    {
        $id=DB::table('users')->insertGetId(['name'=>$role,'email'=>uniqid().'@example.test']);$u=User::findOrFail($id);$u->assignRole($role);return $u;
    }
    private function payment(array $attributes=[]): QuickPayment
    {
        return QuickPayment::create(array_merge(['uuid'=>(string)\Illuminate\Support\Str::uuid(),'token_hash'=>hash('sha256',str_repeat('a',64)),
            'payment_concept'=>'Investigación genealógica','payer_name'=>'Invitado de prueba','payer_email'=>'guest@example.test','amount_minor'=>50000,'currency'=>'EUR','stripe_mode'=>'test','checkout_session_id'=>'cs_test_fixture'],$attributes));
    }
    private function stripeSession(QuickPayment $p,array $changes=[]): array
    {
        return array_replace_recursive(['id'=>$p->checkout_session_id,'object'=>'checkout.session','status'=>'complete','payment_status'=>'paid','livemode'=>false,
            'amount_total'=>$p->amount_minor,'currency'=>'eur','payment_intent'=>'pi_fixture','client_reference_id'=>$p->uuid,'metadata'=>['sefar_flow'=>'quick_payment','quick_payment'=>$p->uuid]],$changes);
    }
    private function webhook(array $object,array $extra=[],$secret='whsec_test')
    {
        $json=json_encode(array_replace(['id'=>'evt_fixture','object'=>'event','type'=>'checkout.session.completed','livemode'=>false,'data'=>['object'=>$object]],$extra));
        $time=time();$signature=hash_hmac('sha256',$time.'.'.$json,$secret);
        return $this->call('POST',route('quick-payments.webhook'),[],[],[],['CONTENT_TYPE'=>'application/json','HTTP_STRIPE_SIGNATURE'=>'t='.$time.',v1='.$signature],$json);
    }
    public function test_guest_can_start_a_payment_without_creating_a_user_and_same_reference_is_idempotent(): void
    {
        $this->get(route('quick-payments.create'))->assertOk()->assertSee('Nombre')->assertSee('css/sefar.css')->assertSee('sefar-form')->assertDontSee('name="password"',false);
        $token=str_repeat('b',64);$payload=['request_key'=>$token,'payment_concept'=>'Inicial de investigación','payer_name'=>'Persona pagadora','payer_email'=>'payer@example.test','amount'=>'500.00','currency'=>'USD'];
        $this->mock(QuickPaymentStripeGateway::class)->shouldReceive('create')->once()->withArgs(fn($data,$key)=>$data['line_items'][0]['price_data']['unit_amount']===50000&&$data['line_items'][0]['price_data']['currency']==='eur'&&$data['customer_email']==='payer@example.test'&&str_contains($data['success_url'],'/pago-rapido/'.$token))
            ->andReturn(['id'=>'cs_test_checkout','livemode'=>false,'url'=>'https://checkout.stripe.com/c/pay/test']);
        $this->post(route('quick-payments.store'),$payload)->assertRedirect('https://checkout.stripe.com/c/pay/test');
        $this->post(route('quick-payments.store'),$payload)->assertRedirect('https://checkout.stripe.com/c/pay/test');
        $this->assertDatabaseCount('quick_payments',1);$this->assertDatabaseCount('users',0);Mail::assertNothingSent();
        $p=QuickPayment::sole();$this->assertSame('pending',$p->status);$this->assertNotSame($p->payer_email,$p->getRawOriginal('payer_email'));
        $payload['payment_concept']='Otro servicio';
        $this->post(route('quick-payments.store'),$payload)->assertConflict();
        $payload['payment_concept']='Inicial de investigación';
        $payload['amount']='501.00';$this->post(route('quick-payments.store'),$payload)->assertConflict();
    }
    public function test_stripe_rejection_logs_safe_diagnostics_without_losing_the_payment_reference(): void
    {
        \Illuminate\Support\Facades\Log::spy();
        $error=\Stripe\Exception\InvalidRequestException::factory(
            'Sensitive payer@example.test sk_live_private',400,null,
            ['error'=>['param'=>'success_url','message'=>'Sensitive raw response']],
            ['Request-Id'=>'req_checkout_failure'],'url_invalid'
        );
        $payload=['request_key'=>str_repeat('e',64),'payment_concept'=>'Consulta','payer_name'=>'Guest','payer_email'=>'payer@example.test','amount'=>'50.00'];
        $keys=[];
        $this->mock(QuickPaymentStripeGateway::class)->shouldReceive('create')->twice()
            ->andReturnUsing(function($data,$key)use(&$keys,$error){
                $keys[]=$key;
                if(count($keys)===1)throw $error;
                return ['id'=>'cs_test_retried','livemode'=>false,'url'=>'https://checkout.stripe.com/c/pay/retried'];
            });
        $this->from(route('quick-payments.create'))->post(route('quick-payments.store'),$payload)
            ->assertRedirect(route('quick-payments.create'))->assertSessionHasErrors('payment')
            ->assertSessionHasInput('request_key',$payload['request_key']);
        $this->assertStringContainsString('Administración debe revisar',session('errors')->first('payment'));
        $this->assertStringNotContainsString('sk_live_private',session('errors')->first('payment'));
        \Illuminate\Support\Facades\Log::shouldHaveReceived('warning')->once()->withArgs(function($message,$context){
            $this->assertSame('Quick payment Stripe checkout failed',$message);
            $this->assertSame('req_checkout_failure',$context['stripe_request_id']);
            $this->assertSame('url_invalid',$context['stripe_code']);
            $this->assertSame('success_url',$context['stripe_param']);
            $this->assertStringNotContainsString('payer@example.test',json_encode($context));
            $this->assertStringNotContainsString('sk_live_private',json_encode($context));
            return true;
        });
        $this->post(route('quick-payments.store'),$payload)->assertRedirect('https://checkout.stripe.com/c/pay/retried');
        $this->assertSame($keys[0],$keys[1]);
        $this->assertDatabaseCount('quick_payments',1);
        $this->assertSame('pending',QuickPayment::sole()->status);
    }

    public function test_checkout_sends_the_supported_card_filter_through_the_stripe_sdk(): void
    {
        $original=(new \ReflectionProperty(\Stripe\ApiRequestor::class,'_httpClient'))->getValue();
        $transport=\Mockery::mock(\Stripe\HttpClient\ClientInterface::class);
        $transport->shouldReceive('request')->once()->andReturnUsing(function($method,$url,$headers,$params){
            $this->assertSame('post',strtolower($method));
            $this->assertSame('/v1/checkout/sessions',parse_url($url,PHP_URL_PATH));
            $this->assertArrayNotHasKey('payment_method_types',$params);
            $this->assertSame(['card'],$params['allowed_payment_method_types']);
            $this->assertSame('required', $params['billing_address_collection']);
            $this->assertSame('always', $params['customer_creation']);
            $this->assertSame(12300,$params['line_items'][0]['price_data']['unit_amount']);
            $this->assertSame('eur',$params['line_items'][0]['price_data']['currency']);
            return [json_encode(['id'=>'cs_test_supported','object'=>'checkout.session','livemode'=>false,
                'url'=>'https://checkout.stripe.com/c/pay/supported']),200,[]];
        });
        \Stripe\ApiRequestor::setHttpClient($transport);
        try {
            $this->post(route('quick-payments.store'),['request_key'=>str_repeat('f',64),
                'payment_concept'=>'Consulta','payer_name'=>'Guest','payer_email'=>'guest@example.test','amount'=>'123.00'])
                ->assertRedirect('https://checkout.stripe.com/c/pay/supported');
            $this->assertSame('cs_test_supported',QuickPayment::sole()->checkout_session_id);
        } finally {
            \Stripe\ApiRequestor::setHttpClient($original);
        }
    }

    public function test_only_signed_matching_confirmed_stripe_events_mark_paid_and_notify_once(): void
    {
        Bus::fake();$p=$this->payment();$session=$this->stripeSession($p);
        $this->webhook($session,[],'wrong')->assertBadRequest();$this->assertSame('pending',$p->fresh()->status);
        $this->webhook(array_replace($session,['amount_total'=>100]))->assertOk();
        $this->webhook($session,['account'=>'acct_foreign'])->assertOk();
        $this->webhook($session,['livemode'=>true])->assertOk();
        $this->webhook(array_replace($session,['payment_status'=>'unpaid']))->assertOk();
        $this->assertSame('pending',$p->fresh()->status);Mail::assertNothingSent();
        $this->webhook($session)->assertOk();$this->webhook($session)->assertOk();
        $this->assertSame('paid',$p->fresh()->status);$this->assertNull($p->fresh()->notification_sent_at);
        Bus::assertDispatchedAfterResponse(\App\Jobs\SendQuickPaymentNotification::class);
        $job=new \App\Jobs\SendQuickPaymentNotification($p->id);$job->handle(app(QuickPaymentCheckout::class));$job->handle(app(QuickPaymentCheckout::class));
        $this->assertNotNull($p->fresh()->notification_sent_at);
        Mail::assertSent(QuickPaymentReceived::class,1);$this->assertDatabaseCount('users',0);
    }
    public function test_accounting_notification_contains_verified_billing_and_beneficiaries(): void
    {
        Bus::fake();
        $p = $this->payment(['payment_details' => ['beneficiary_type' => 'group', 'beneficiaries' => [
            ['name' => 'Persona Uno', 'passport' => 'DOC-101', 'amount_minor' => 25000],
            ['name' => 'Persona Dos', 'passport' => 'DOC-202', 'amount_minor' => 25000],
        ]]]);
        $session = $this->stripeSession($p, ['customer' => 'cus_accounting', 'customer_details' => [
            'name' => 'Titular Stripe', 'email' => 'billing@example.test',
            'address' => ['line1' => 'Calle de prueba', 'city' => 'Lima', 'country' => 'PE'],
        ]]);
        $this->webhook($session)->assertOk();
        $p->refresh();
        $this->assertSame('cus_accounting', data_get($p->payment_details, 'stripe_accounting.customer_id'));
        $this->assertStringNotContainsString('Calle de prueba', $p->getRawOriginal('payment_details'));
        app(QuickPaymentCheckout::class)->notify($p->id);
        Mail::assertSent(QuickPaymentReceived::class, fn ($mail) => $mail->hasTo('contabilidad@sefarvzla.com'));
        $html = (new QuickPaymentReceived($p))->render();
        foreach (['Persona Uno', 'Persona Dos', 'DOC-101', 'DOC-202', '250', 'Titular Stripe', 'billing@example.test', 'Calle de prueba', 'cus_accounting'] as $value) {
            $this->assertStringContainsString($value, $html);
        }
        $this->webhook($session)->assertOk();
        app(QuickPaymentCheckout::class)->notify($p->id);
        Mail::assertSent(QuickPaymentReceived::class, 1);
    }

    public function test_return_url_does_not_trust_browser_claims_and_private_tokens_are_required(): void
    {
        $p=$this->payment();$this->mock(QuickPaymentStripeGateway::class)->shouldReceive('retrieve')->with($p->checkout_session_id)->once()->andReturn($this->stripeSession($p,['payment_status'=>'unpaid','status'=>'open']));
        $this->get(route('quick-payments.status',str_repeat('a',64)).'?paid=1&amount=1')->assertOk()->assertHeader('Referrer-Policy','no-referrer');
        $this->assertSame('pending',$p->fresh()->status);Mail::assertNothingSent();
        $this->get(route('quick-payments.status',str_repeat('c',64)))->assertNotFound();
    }
    public function test_admin_can_link_confirmed_payment_but_staff_clients_and_reassignment_are_denied(): void
    {
        config(['services.stripe.secret'=>'sk_live_fixture']);$p=$this->payment(['status'=>'paid','paid_at'=>now(),'payment_intent_id'=>'pi_fixture','stripe_mode'=>'live']);$client=$this->actor('Cliente');$admin=$this->actor('Administrador');
        $this->get(route('quick-payments.admin.index'))->assertRedirect();
        $this->actingAs($this->actor('Empleado'))->get(route('quick-payments.admin.index'))->assertForbidden();
        $client->givePermissionTo('admin.payments');$this->actingAs($client)->post(route('quick-payments.admin.match',$p),['payment_concept'=>'Investigación genealógica','client_id'=>$client->id,'note'=>'Test'])->assertForbidden();
        $this->actingAs($admin)->get(route('quick-payments.admin.index'))->assertOk()->assertSee('Invitado de prueba');
        $this->post(route('quick-payments.admin.match',$p),['payment_concept'=>'Investigación genealógica','client_id'=>$client->id,'note'=>'Referencia bancaria revisada'])->assertRedirect();
        $this->assertSame($client->id,(int)$p->fresh()->matched_client_id);
        $this->assertNotNull($p->fresh()->factura_id);
        $this->assertDatabaseHas('facturas',['id'=>$p->fresh()->factura_id,'id_cliente'=>$client->id]);
        $this->assertDatabaseHas('compras',['id_user'=>$client->id,'source'=>'quick_payment','descripcion'=>'Investigación genealógica','pagado'=>1]);
        $this->post(route('quick-payments.admin.match',$p),['payment_concept'=>'Investigación genealógica','client_id'=>$client->id,'note'=>'Reintento'])->assertRedirect();
        $this->assertDatabaseCount('facturas',1);
        $this->assertDatabaseCount('compras',1);
        $this->post(route('quick-payments.admin.match',$p),['payment_concept'=>'Investigación genealógica','client_id'=>$this->actor('Cliente')->id,'note'=>'Otro'])->assertConflict();
    }
    public function test_administration_can_distinguish_pending_failed_and_sent_payment_notices(): void
    {
        $payment = $this->payment(['status' => 'paid', 'paid_at' => now(), 'payment_intent_id' => 'pi_fixture']);
        $this->actingAs($this->actor('Administrador'))->get(route('quick-payments.admin.index'))
            ->assertOk()->assertSee('Aviso al equipo')->assertSee('Aviso pendiente');
        $payment->update(['notification_failed' => true]);
        $this->get(route('quick-payments.admin.index'))->assertOk()->assertSee('Aviso fallido · reintento pendiente');
        $payment->update(['notification_sent_at' => now(), 'notification_failed' => false]);
        $this->get(route('quick-payments.admin.index'))->assertOk()->assertSee('Aviso enviado')->assertDontSee('Aviso pendiente');
        Mail::assertNothingSent();
    }

    public function test_invalid_amounts_and_unconfirmed_matches_are_rejected(): void
    {
        $this->mock(QuickPaymentStripeGateway::class)->shouldNotReceive('create');
        foreach(['0','0.50','-1','500.123','100000.01']as$amount)$this->postJson(route('quick-payments.store'),['request_key'=>str_repeat('d',64),'payment_concept'=>'Consulta','payer_name'=>'Guest','payer_email'=>'guest@example.test','amount'=>$amount])->assertUnprocessable();
        $this->assertDatabaseCount('quick_payments',0);
        $p=$this->payment();$this->actingAs($this->actor('Administrador'))->post(route('quick-payments.admin.match',$p),['payment_concept'=>'Investigación genealógica','client_id'=>$this->actor('Cliente')->id,'note'=>'Pending'])->assertConflict();
    }
    public function test_notification_failure_is_retried_without_losing_the_confirmed_payment(): void
    {
        Bus::fake();$p=$this->payment();
        Mail::shouldReceive('to')->once()->andThrow(new \RuntimeException('mail unavailable'));
        $this->assertTrue(app(QuickPaymentCheckout::class)->confirm($this->stripeSession($p)));
        $this->assertSame('paid',$p->fresh()->status);
        (new \App\Jobs\SendQuickPaymentNotification($p->id))->handle(app(QuickPaymentCheckout::class));
        $this->assertTrue($p->fresh()->notification_failed);
        $this->assertNull($p->fresh()->notification_sent_at);
        Mail::swap(new \Illuminate\Mail\MailManager(app()));
        Mail::fake();
        app(QuickPaymentCheckout::class)->notify($p->id);
        Mail::assertSent(QuickPaymentReceived::class,1);
        $this->assertNotNull($p->fresh()->notification_sent_at);
    }

    public function test_return_page_confirms_the_payment_before_sending_the_internal_notice(): void
    {
        Bus::fake(); $p=$this->payment();
        $this->mock(QuickPaymentStripeGateway::class)->shouldReceive('retrieve')->once()->andReturn($this->stripeSession($p));
        $this->get(route('quick-payments.status',str_repeat('a',64)))->assertOk()->assertSee('Pago confirmado');
        $this->assertSame('paid',$p->fresh()->status); Mail::assertNothingSent();
        Bus::assertDispatchedAfterResponse(\App\Jobs\SendQuickPaymentNotification::class);
        (new \App\Jobs\SendQuickPaymentNotification($p->id))->handle(app(QuickPaymentCheckout::class));
        Mail::assertSent(QuickPaymentReceived::class,1);
    }
    public function test_background_reconciliation_rotates_pending_rows_and_never_starves_notifications(): void
    {
        for($i=1;$i<=101;$i++)$last=$this->payment(['token_hash'=>hash('sha256','pending-'.$i),'checkout_session_id'=>'cs_test_pending'.$i]);
        $paid=$this->payment(['token_hash'=>hash('sha256','already-paid'),'checkout_session_id'=>'cs_test_paid','status'=>'paid','paid_at'=>now(),'payment_intent_id'=>'pi_paid']);
        $this->mock(QuickPaymentStripeGateway::class)->shouldReceive('retrieve')->andReturn(['object'=>'checkout.session','status'=>'open','payment_status'=>'unpaid']);
        $this->artisan('payments:reconcile-quick')->assertSuccessful();
        Mail::assertSent(QuickPaymentReceived::class,1);
        $this->assertNotNull($paid->fresh()->notification_sent_at);
        $this->assertNull($last->fresh()->last_checked_at);
        $this->artisan('payments:reconcile-quick')->assertSuccessful();
        $this->assertNotNull($last->fresh()->last_checked_at);
    }
    public function test_stripe_uuid_currency_and_mode_must_match_and_test_payments_cannot_be_linked(): void
    {
        $p=$this->payment();
        foreach([
            ['currency'=>'usd'],['metadata'=>['quick_payment'=>'wrong']],['client_reference_id'=>'wrong'],['livemode'=>true],['object'=>'payment_intent'],
        ]as$changes)$this->assertFalse(app(QuickPaymentCheckout::class)->confirm($this->stripeSession($p,$changes)));
        $this->assertSame('pending',$p->fresh()->status);Mail::assertNothingSent();
        $p->update(['status'=>'paid','paid_at'=>now()]);
        $this->actingAs($this->actor('Administrador'))->post(route('quick-payments.admin.match',$p),['payment_concept'=>'Investigación genealógica','client_id'=>$this->actor('Cliente')->id,'note'=>'Test'])->assertConflict();
    }

    public function test_finance_search_and_matched_relations_preserve_blocked_client_privacy(): void
    {
        Schema::create('user_access_blocks',function(Blueprint $t):void{$t->id();$t->unsignedBigInteger('user_id');});
        $client=$this->actor('Cliente');
        DB::table('users')->where('id',$client->id)->update(['name'=>'PrivateBlockedPerson','email'=>'private-blocked@example.test']);
        DB::table('user_access_blocks')->insert(['user_id'=>$client->id]);
        config(['services.stripe.secret'=>'sk_live_fixture']);
        $payment=$this->payment(['status'=>'paid','stripe_mode'=>'live','matched_client_id'=>$client->id]);
        $finance=$this->actor('Empleado');$finance->givePermissionTo('admin.payments');
        $this->actingAs($finance)->get(route('quick-payments.admin.index',['client_q'=>'Private']))->assertOk()
            ->assertDontSee('PrivateBlockedPerson')->assertDontSee('private-blocked@example.test');
        $this->post(route('quick-payments.admin.match',$payment),['payment_concept'=>'Investigación genealógica','client_id'=>$client->id,'note'=>'Private target'])->assertNotFound();
    }

    public function test_banca_online_url_now_opens_quick_payment_and_archive_routes_remain_separate(): void
    {
        $this->assertSame('/banca-online-2026',route('quick-payments.create',[],false));
        $this->get('/banca-online-2026')->assertOk()->assertSee('Banca Online 2026')->assertSee('name="amount"',false)->assertSee('css/sefar.css');
        $this->get('/pago-rapido')->assertRedirect(route('quick-payments.create'));
        $token=str_repeat('a',64);
        $this->assertSame('/pago-rapido/'.$token,route('quick-payments.status',$token,false));
        foreach ([$token, 'pago/old-payment-token', 'gracias/old-payment-token', 'espana/plan/extra', 'desconocido'] as $path) {
            $this->get('/banca-online-2026/'.$path.'?origen=antiguo')->assertStatus(303)->assertRedirect(route('quick-payments.create'))->assertHeader('Referrer-Policy','no-referrer');
        }
        $this->post('/banca-online-2026/pago/old-payment-token/stripe')->assertStatus(303)->assertRedirect(route('quick-payments.create'));
        $this->assertSame('/banca-online-2026-anterior',route('banca-online.index',[],false));
        $this->assertSame('/admin/banca-online-2026-anterior',route('admin.banca-online.index',[],false));
        $this->actingAs($this->actor('Administrador'))->get('/admin/banca-online-2026')->assertRedirect(route('quick-payments.admin.index'));
    }

}
