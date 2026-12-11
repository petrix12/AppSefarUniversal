<?php

namespace Tests\Feature;

use App\Models\{CrmQuote, Lead, User};
use Illuminate\Support\Facades\{Auth, DB, Queue, Schema};
use Spatie\Permission\Models\{Permission, Role};
use Tests\TestCase;

class ExternalCommunicationIngestionTest extends TestCase
{
    use \Tests\Concerns\RegistrationSchema;

    private User $admin;
    private User $staff;
    private User $client;
    private $service;

    protected function setUp(): void
    {
        parent::setUp();
        config(['database.default'=>'sqlite','database.connections.sqlite.database'=>':memory:','cache.default'=>'array','session.driver'=>'array',
            'app.key'=>'base64:'.base64_encode(str_repeat('e',32))]);
        DB::purge('sqlite');
        Queue::fake();
        $this->createRegistrationSchema();
        Schema::table('users',fn ($table)=>$table->unsignedBigInteger('owner_id')->nullable());
        Schema::table('servicios',fn ($table)=>$table->text('descripcion_publica')->nullable());
        $this->service=\App\Models\Servicio::create(['nombre'=>'Servicio de prueba','id_hubspot'=>'test','precio'=>100]);
        $this->artisan('migrate',['--path'=>[
            'database/migrations/2026_11_23_090000_create_leads_table.php',
            'database/migrations/2026_11_23_110000_create_crm_activities_and_quotes.php',
            'database/migrations/2026_11_27_190000_create_app_mail_logs_table.php',
            'database/migrations/2026_12_01_120000_extend_crm_quotes_with_templates_delivery_and_payment.php',
            'database/migrations/2026_12_01_140000_allow_installments_for_crm_quotes.php',
            'database/migrations/2026_12_02_130000_add_soft_deletes_to_crm_quotes.php',
            'database/migrations/2026_12_04_140000_create_communications_and_quote_automations.php',
            'database/migrations/2026_12_10_190000_add_external_source_to_communication_threads.php',
            'database/migrations/2026_12_11_010000_create_whatsapp_qr_accounts.php',
            'database/migrations/2019_12_14_000001_create_personal_access_tokens_table.php',
            'database/migrations/2026_08_20_120000_add_expires_at_to_personal_access_tokens_table_if_missing.php',
        ]])->assertExitCode(0);

        Role::findOrCreate('Administrador');
        Role::findOrCreate('Ventas');
        Permission::findOrCreate('crud.users.index');
        Role::findByName('Ventas')->givePermissionTo('crud.users.index');
        $this->admin=User::factory()->create()->syncRoles('Administrador');
        $this->staff=User::factory()->create()->syncRoles('Ventas');
        $this->client=User::factory()->create(['owner_id'=>$this->staff->id])->syncRoles('Cliente');
    }

    public function test_ingestion_requires_a_bearer_token_with_ingest_ability_and_rejects_client_accounts(): void
    {
        $payload=$this->clientPayload();
        $this->postJson(route('api.communications.external'),$payload)->assertUnauthorized();
        Auth::forgetGuards();
        $this->withToken($this->staff->createToken('read-only',['read'])->plainTextToken)
            ->postJson(route('api.communications.external'),$payload)->assertForbidden();
        $this->assertSame(0,\App\Models\CommunicationMessage::count());
    }

    public function test_client_bearer_is_rejected_even_when_it_has_the_ingestion_ability(): void
    {
        $clientToken=$this->client->createToken('client-ingest',['communications:ingest'])->plainTextToken;
        $this->withToken($clientToken)->postJson(route('api.communications.external'),$this->clientPayload())->assertForbidden();
        $this->assertSame(0,\App\Models\CommunicationMessage::count());
    }

    public function test_staff_scope_admin_access_idempotence_conflict_encryption_and_no_sending(): void
    {
        $payload=$this->clientPayload();
        $lead=Lead::create(['nombre'=>'Mixed principal','user_id'=>$this->staff->id]);
        $token=$this->staff->createToken('ingest',['communications:ingest'])->plainTextToken;
        Auth::forgetGuards();
        $this->withToken($token)->postJson(route('api.communications.external'),array_replace($payload,['lead_id'=>$lead->id]))->assertStatus(422);
        Auth::forgetGuards();
        $first=$this->withToken($token)->postJson(route('api.communications.external'),$payload)
            ->assertCreated()->assertJsonPath('duplicate',false)->assertHeader('Cache-Control','no-store, private');
        $id=$first->json('id');
        $this->withToken($token)->postJson(route('api.communications.external'),$payload)
            ->assertOk()->assertJsonPath('id',$id)->assertJsonPath('duplicate',true);
        Auth::forgetGuards();
        $this->withToken($token)->postJson(route('api.communications.external'),array_replace($payload,['body'=>'contenido alterado']))
            ->assertStatus(409);

        $message=\App\Models\CommunicationMessage::findOrFail($id);
        $this->assertSame('received',$message->status);
        $this->assertSame($payload['body'],$message->body);
        $this->assertSame(\Carbon\CarbonImmutable::parse($payload['occurred_at'])->utc()->toIso8601String(),$message->received_at->utc()->toIso8601String());
        $raw=DB::table('communication_messages')->where('id',$id)->value('body');
        $rawHeaders=DB::table('communication_messages')->where('id',$id)->value('headers');
        $this->assertNotSame($payload['body'],$raw);
        $this->assertStringNotContainsString($payload['external_event_id'],$rawHeaders);
        $this->assertSame('platform_x', $message->thread->external_source);
        $this->assertSame(hash('sha256',$payload['conversation_id']),$message->thread->conversation_id);
        $this->assertSame(1,\App\Models\CommunicationMessage::count());
        $this->assertSame(0,\App\Models\CrmQuoteAutomationTask::count());
        Queue::assertNothingPushed();

        $otherClient=User::factory()->create()->syncRoles('Cliente');
        $outOfScope=$this->clientPayload(['client_id'=>$otherClient->id]);
        Auth::forgetGuards();
        $this->withToken($token)->postJson(route('api.communications.external'),$outOfScope)->assertForbidden();
    }

    public function test_administrator_can_ingest_for_a_contact_outside_staff_scope(): void
    {
        $otherClient=User::factory()->create()->syncRoles('Cliente');
        $token=$this->admin->createToken('admin-ingest',['communications:ingest'])->plainTextToken;
        $response=$this->withToken($token)->postJson(route('api.communications.external'),$this->clientPayload(['client_id'=>$otherClient->id]));
        $this->assertSame(201,$response->status(),$response->content());
        $this->assertSame(1,\App\Models\CommunicationThread::count());
    }

    public function test_leads_require_the_assignee_and_quote_ids_must_match_the_selected_identity(): void
    {
        $lead=Lead::create(['nombre'=>'Prospecto','email'=>'not-used@example.test','user_id'=>$this->staff->id]);
        $token=$this->staff->createToken('ingest',['communications:ingest'])->plainTextToken;
        $leadPayload=$this->clientPayload(['client_id'=>null,'lead_id'=>$lead->id,'channel'=>'email']);
        $this->withToken($token)->postJson(route('api.communications.external'),$leadPayload)->assertCreated();

        $quote=CrmQuote::create(['quote_number'=>'EXT-QUOTE-1','client_id'=>$this->client->id,'servicio_id'=>$this->service->id,
            'title'=>'Presupuesto de prueba','subtotal'=>100,'tax_amount'=>0,'total'=>100,'status'=>'draft']);
        $valid=$this->clientPayload(['external_event_id'=>'event-quote-ok','conversation_id'=>'thread-quote-ok','quote_id'=>$quote->id]);
        $this->withToken($token)->postJson(route('api.communications.external'),$valid)->assertCreated();
        $otherClient=User::factory()->create(['owner_id'=>$this->staff->id])->syncRoles('Cliente');
        $wrong=$this->clientPayload(['external_event_id'=>'event-quote-wrong','conversation_id'=>'thread-quote-wrong','quote_id'=>$quote->id,'client_id'=>$otherClient->id]);
        $this->withToken($token)->postJson(route('api.communications.external'),$wrong)->assertForbidden();

        $unassigned=Lead::create(['nombre'=>'Sin asignar','user_id'=>null]);
        $this->withToken($token)->postJson(route('api.communications.external'),$this->clientPayload([
            'client_id'=>null,'lead_id'=>$unassigned->id,'external_event_id'=>'unassigned','conversation_id'=>'unassigned',
        ]))->assertForbidden();
    }

    public function test_same_conversation_cannot_be_reused_for_another_contact_or_channel(): void
    {
        $token=$this->staff->createToken('ingest',['communications:ingest'])->plainTextToken;
        $this->withToken($token)->postJson(route('api.communications.external'),$this->clientPayload())->assertCreated();
        $this->withToken($token)->postJson(route('api.communications.external'),$this->clientPayload([
            'external_event_id'=>'event-other','client_id'=>User::factory()->create(['owner_id'=>$this->staff->id])->syncRoles('Cliente')->id,
        ]))->assertStatus(409);
        $this->withToken($token)->postJson(route('api.communications.external'),$this->clientPayload([
            'external_event_id'=>'event-channel','channel'=>'telegram',
        ]))->assertStatus(409);
        $this->assertSame(1,\App\Models\CommunicationThread::count());
        $this->assertSame(1,\App\Models\CommunicationMessage::count());
    }

    private function clientPayload(array $overrides=[]): array
    {
        return array_replace([
            'client_id'=>$this->client->id,'source_slug'=>'platform_x','external_event_id'=>'event-1',
            'conversation_id'=>'conversation-original-id','external_message_id'=>'message-1','channel'=>'whatsapp',
            'direction'=>'in','body'=>'Mensaje histórico sin procesar','subject'=>null,
            'occurred_at'=>'2026-12-10T12:30:00Z',
        ],$overrides);
    }
}
