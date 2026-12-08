<?php

namespace Tests\Feature;

use App\Models\MarketingList;
use App\Models\User;
use App\Services\HubspotService;
use App\Services\MarketingAudienceImporter;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schema;
use Mockery;
use Tests\TestCase;

class MarketingLeadSegmentsTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:']);
        DB::purge('sqlite');
        $this->createSchema();
        Mail::fake();
    }

    protected function tearDown(): void
    {
        foreach (['marketing_list_members', 'marketing_contact_sources', 'marketing_contacts', 'marketing_lists', 'leads', 'model_has_roles', 'roles', 'users'] as $table) {
            Schema::dropIfExists($table);
        }
        parent::tearDown();
    }

    public function test_lead_filters_are_combined_case_insensitive_emails_are_deduplicated_and_source_is_a_snapshot(): void
    {
        $owner = $this->user('owner@example.test');
        $first = $this->lead(['nombre' => 'Ada Lovelace', 'email' => 'ADA@example.test', 'origen' => 'evento', 'etapa' => 'calificado', 'user_id' => $owner]);
        $this->lead(['nombre' => 'Ada Duplicate', 'email' => 'ada@EXAMPLE.test', 'origen' => 'evento', 'etapa' => 'calificado', 'user_id' => $owner]);
        $this->lead(['email' => 'different@example.test', 'origen' => 'evento-extra', 'etapa' => 'calificado', 'user_id' => $owner]);
        $this->lead(['email' => 'closed@example.test', 'origen' => 'evento', 'etapa' => 'calificado', 'estado' => 'perdido', 'user_id' => $owner]);
        $this->lead(['email' => 'unassigned@example.test', 'origen' => 'evento', 'etapa' => 'calificado']);
        $list = $this->list();
        $config = ['lead_estado' => 'abierto', 'lead_etapa' => 'calificado', 'lead_origen' => 'evento', 'lead_responsable' => (string) $owner];

        $count = $this->importer()->import($list, 'leads', $config);

        $this->assertSame(1, $count);
        $this->assertSame(1, $list->members()->count());
        $member = $list->members()->first();
        $contact = $member->contact;
        $this->assertSame('ada@example.test', $contact->email);
        $this->assertSame('Ada', $contact->first_name);
        $this->assertSame('Lovelace', $contact->last_name);
        $this->assertSame($first, $member->source_data['lead_id']);
        $this->assertSame($config, $list->fresh()->source_config);
        $this->assertSame('leads', $list->fresh()->source_type);
        $this->assertSame(5, DB::table('leads')->count());
        $this->assertSame(1, DB::table('users')->count());
        Mail::assertNothingOutgoing();
    }

    public function test_internal_users_used_as_lead_emails_are_excluded_but_client_accounts_are_not_internal(): void
    {
        $internalId = $this->user('internal@example.test');
        $clientId = $this->user('client@example.test');
        $clientRole = DB::table('roles')->insertGetId(['name' => 'Cliente', 'guard_name' => 'web']);
        DB::table('model_has_roles')->insert(['role_id' => $clientRole, 'model_type' => User::class, 'model_id' => $clientId]);
        $this->lead(['email' => 'internal@example.test']);
        $clientLead = $this->lead(['email' => 'client@example.test']);
        $list = $this->list();

        $this->assertSame(1, $this->importer()->import($list, 'leads', ['lead_estado' => 'abierto']));
        $this->assertDatabaseHas('marketing_contact_sources', ['source_id' => (string) $clientLead]);
        $this->assertDatabaseMissing('marketing_contact_sources', ['source_id' => '1']);
        $this->assertSame(2, DB::table('users')->count());
        $this->assertNotNull($internalId);
    }

    public function test_empty_reimport_rolls_back_membership_and_list_metadata(): void
    {
        $list = $this->list();
        $contact = DB::table('marketing_contacts')->insertGetId(['email' => 'existing@example.test', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('marketing_list_members')->insert(['marketing_list_id' => $list->id, 'marketing_contact_id' => $contact, 'created_at' => now(), 'updated_at' => now()]);
        $list->update(['source_type' => 'csv', 'source_config' => ['old' => true], 'last_imported_at' => now()->subDay()]);
        $before = $list->fresh()->last_imported_at;

        try {
            $this->importer()->import($list, 'leads', ['lead_estado' => 'abierto', 'lead_origen' => 'no-match']);
            $this->fail('Expected an empty reimport to be rejected.');
        } catch (\RuntimeException $exception) {
            $this->assertStringContainsString('se conservó la audiencia actual', $exception->getMessage());
        }

        $this->assertSame(1, $list->members()->count());
        $this->assertSame('csv', $list->fresh()->source_type);
        $this->assertSame(['old' => true], $list->fresh()->source_config);
        $this->assertEquals($before, $list->fresh()->last_imported_at);
    }

    public function test_import_preserves_existing_unsubscribe_and_bounce_suppression(): void
    {
        $unsubscribed = now()->subDays(2);
        $bounced = now()->subDay();
        $unsubContact = DB::table('marketing_contacts')->insertGetId(['email' => 'unsub@example.test', 'unsubscribed_at' => $unsubscribed, 'created_at' => now(), 'updated_at' => now()]);
        DB::table('marketing_contacts')->insert(['email' => 'bounce@example.test', 'suppressed_at' => $bounced, 'suppression_reason' => 'bounce', 'created_at' => now(), 'updated_at' => now()]);
        $this->lead(['email' => 'unsub@example.test']);
        $this->lead(['email' => 'bounce@example.test']);

        $this->importer()->import($this->list(), 'leads', ['lead_estado' => 'abierto']);

        $this->assertEquals($unsubscribed, DB::table('marketing_contacts')->where('id', $unsubContact)->value('unsubscribed_at'));
        $this->assertEquals($bounced, DB::table('marketing_contacts')->where('email', 'bounce@example.test')->value('suppressed_at'));
        $this->assertSame('bounce', DB::table('marketing_contacts')->where('email', 'bounce@example.test')->value('suppression_reason'));
    }

    public function test_controller_rejects_client_as_lead_responsible(): void
    {
        $clientId = $this->user('client-owner@example.test');
        $clientRole = DB::table('roles')->insertGetId(['name' => 'Cliente', 'guard_name' => 'web']);
        DB::table('model_has_roles')->insert(['role_id' => $clientRole, 'model_type' => User::class, 'model_id' => $clientId]);
        $this->withoutMiddleware();

        $response = $this->from('/admin/marketing/lists')->post('/admin/marketing/lists/import', [
            'name' => 'Invalid owner segment', 'source' => 'leads', 'lead_responsable' => (string) $clientId,
        ]);

        $response->assertRedirect('/admin/marketing/lists')->assertSessionHasErrors('lead_responsable');
        $this->assertDatabaseMissing('marketing_lists', ['name' => 'Invalid owner segment']);
        Mail::assertNothingOutgoing();
    }

    private function importer(): MarketingAudienceImporter
    {
        return new MarketingAudienceImporter(Mockery::mock(HubspotService::class));
    }

    private function user(string $email): int
    {
        return DB::table('users')->insertGetId(['name' => $email, 'email' => $email]);
    }

    private function lead(array $attributes): int
    {
        $id = (int) DB::table('leads')->insertGetId(array_merge([
            'nombre' => 'Test Lead', 'email' => 'lead@example.test', 'telefono' => '555-0100',
            'hubspot_id' => null, 'origen' => 'web', 'etapa' => 'nuevo', 'estado' => 'abierto',
            'user_id' => null, 'converted_user_id' => null, 'converted_at' => null,
            'created_at' => now(), 'updated_at' => now(),
        ], $attributes));

        return $id;
    }

    private function list(): MarketingList
    {
        return MarketingList::create(['name' => 'Test list', 'source_type' => 'leads']);
    }

    private function createSchema(): void
    {
        Schema::create('users', function (Blueprint $table): void { $table->id(); $table->string('name')->nullable(); $table->string('nombres')->nullable(); $table->string('apellidos')->nullable(); $table->string('email')->nullable(); });
        Schema::create('roles', function (Blueprint $table): void { $table->id(); $table->string('name'); $table->string('guard_name'); });
        Schema::create('model_has_roles', function (Blueprint $table): void { $table->unsignedBigInteger('role_id'); $table->string('model_type'); $table->unsignedBigInteger('model_id'); });
        Schema::create('leads', function (Blueprint $table): void { $table->id(); $table->string('nombre'); $table->string('email')->nullable(); $table->string('telefono')->nullable(); $table->string('hubspot_id')->nullable(); $table->string('origen')->nullable(); $table->string('etapa')->default('nuevo'); $table->string('estado')->default('abierto'); $table->unsignedBigInteger('user_id')->nullable(); $table->unsignedBigInteger('converted_user_id')->nullable(); $table->timestamp('converted_at')->nullable(); $table->timestamps(); });
        Schema::create('marketing_lists', function (Blueprint $table): void { $table->id(); $table->string('name'); $table->text('description')->nullable(); $table->string('source_type'); $table->json('source_config')->nullable(); $table->timestamp('last_imported_at')->nullable(); $table->timestamps(); });
        Schema::create('marketing_contacts', function (Blueprint $table): void { $table->id(); $table->string('email')->unique(); $table->string('first_name')->nullable(); $table->string('last_name')->nullable(); $table->string('phone')->nullable(); $table->json('attributes')->nullable(); $table->timestamp('unsubscribed_at')->nullable(); $table->timestamp('suppressed_at')->nullable(); $table->string('suppression_reason')->nullable(); $table->timestamps(); });
        Schema::create('marketing_contact_sources', function (Blueprint $table): void { $table->id(); $table->unsignedBigInteger('marketing_contact_id'); $table->string('source_type'); $table->string('source_id')->nullable(); $table->json('source_data')->nullable(); $table->timestamps(); });
        Schema::create('marketing_list_members', function (Blueprint $table): void { $table->id(); $table->unsignedBigInteger('marketing_list_id'); $table->unsignedBigInteger('marketing_contact_id'); $table->json('source_data')->nullable(); $table->timestamps(); });
    }
}
