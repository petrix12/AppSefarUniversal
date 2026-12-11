<?php

namespace Tests\Feature;

use App\Models\{AppMailLog, CrmQuote, CrmQuoteDelivery, CrmQuotePaymentOrder, CrmQuoteProfile, Servicio, User};
use App\Services\CrmQuoteDashboard;
use Illuminate\Support\Facades\{DB, Schema};
use Tests\TestCase;

class CrmQuoteDashboardAudioTest extends TestCase
{
    use \Tests\Concerns\RegistrationSchema;

    protected function setUp(): void
    {
        parent::setUp();
        config(['database.default'=>'sqlite','database.connections.sqlite.database'=>':memory:','cache.default'=>'array','session.driver'=>'array',
            'app.key'=>'base64:'.base64_encode(str_repeat('a',32))]);
        DB::purge('sqlite');
        $this->createRegistrationSchema();
        Schema::table('users',fn ($table)=>$table->unsignedBigInteger('owner_id')->nullable());
        Schema::table('servicios',fn ($table)=>$table->text('descripcion_publica')->nullable());
        Servicio::create(['nombre'=>'Servicio de prueba','id_hubspot'=>'test','precio'=>100]);
        $this->artisan('migrate',['--path'=>[
            'database/migrations/2026_11_23_090000_create_leads_table.php',
            'database/migrations/2026_11_23_110000_create_crm_activities_and_quotes.php',
            'database/migrations/2026_11_27_190000_create_app_mail_logs_table.php',
            'database/migrations/2026_11_27_200000_add_email_suppressions_and_followup_limits.php',
            'database/migrations/2026_12_01_120000_extend_crm_quotes_with_templates_delivery_and_payment.php',
            'database/migrations/2026_12_01_140000_allow_installments_for_crm_quotes.php',
            'database/migrations/2026_12_02_130000_add_soft_deletes_to_crm_quotes.php',
            'database/migrations/2026_11_04_120000_create_brightbean_integration_tables.php',
            'database/migrations/2026_11_05_170000_create_brightbean_outbound_messages_table.php',
            'database/migrations/2026_12_04_140000_create_communications_and_quote_automations.php',
            'database/migrations/2026_12_10_190000_add_external_source_to_communication_threads.php',
            'database/migrations/2026_12_11_010000_create_whatsapp_qr_accounts.php',
        ]])->assertExitCode(0);
    }

    public function test_the_five_dashboard_cards_filter_by_their_own_conditions_and_distinguish_installments_from_full_payment(): void
    {
        $user=User::factory()->create();
        $sent=$this->quote('sent');
        $this->delivery($sent,'sent');
        $delivered=$this->quote('delivered');
        $this->delivery($delivered,'sent',true);
        $visited=$this->quote('visited');
        $this->delivery($visited,'sent',false,true);
        $undelivered=$this->quote('undelivered');
        $this->delivery($undelivered,'failed');
        $installment=$this->quote('installment','partially_paid');
        $this->payment($installment,$user,'40.00');
        $paid=$this->quote('paid','paid');
        $this->payment($paid,$user,'100.00');

        foreach ([
            'sent'=>[$sent,$delivered,$visited], 'delivered'=>[$delivered], 'visited'=>[$visited],
            'undelivered'=>[$undelivered], 'fully_paid'=>[$paid], 'partially_paid'=>[$installment],
        ] as $focus=>$expected) {
            $result=app(CrmQuoteDashboard::class)->build(['focus'=>$focus]);
            $this->assertEqualsCanonicalizing(array_map(fn ($quote)=>$quote->id,$expected),$result['quotes']->getCollection()->modelKeys(),$focus);
        }
        $result=app(CrmQuoteDashboard::class)->build(['focus'=>'fully_paid']);
        $this->assertSame(1,$result['stats']['fully_paid']);
        $this->assertSame(2,$result['stats']['with_payments']);
    }

    private function quote(string $name,string $status='sent'): CrmQuote
    {
        static $number=0;
        $quote=CrmQuote::create(['quote_number'=>'AUDIO-'.++$number,'title'=>$name,'currency'=>'EUR','subtotal'=>100,'tax_amount'=>0,'total'=>100,'status'=>$status]);
        CrmQuoteProfile::create(['crm_quote_id'=>$quote->id,'content'=>[],'revision'=>1]);
        return $quote;
    }

    private function delivery(CrmQuote $quote,string $status,bool $delivered=false,bool $visited=false): void
    {
        $mail=AppMailLog::create(['provider'=>'test','from_email'=>'sender@example.test','recipients'=>['client@example.test'],
            'status'=>$delivered?'delivered':($status==='failed'?'failed':'accepted'),'delivered_at'=>$delivered?now():null]);
        CrmQuoteDelivery::create(['crm_quote_id'=>$quote->id,'revision'=>1,'kind'=>'quote','sequence'=>0,'reservation_key'=>'audio-'.$quote->id,
            'token_hash'=>hash('sha256','audio-'.$quote->id),'token'=>'audio-token-'.$quote->id,'snapshot'=>[],'recipient_email'=>'client@example.test',
            'status'=>$status,'app_mail_log_id'=>$mail->id,'sent_at'=>in_array($status,['sent','failed'],true)?now():null,'viewed_at'=>$visited?now():null]);
    }

    private function payment(CrmQuote $quote,User $user,string $amount): void
    {
        CrmQuotePaymentOrder::create(['uuid'=>(string)\Illuminate\Support\Str::uuid(),'crm_quote_id'=>$quote->id,'user_id'=>$user->id,
            'revision'=>1,'sequence'=>1,'amount'=>$amount,'currency'=>'EUR','status'=>'paid','snapshot'=>[],'stripe_mode'=>'test','paid_at'=>now()]);
    }
}
