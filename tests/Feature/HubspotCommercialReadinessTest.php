<?php

namespace Tests\Feature;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class HubspotCommercialReadinessTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:', 'cache.default' => 'array']);
        DB::purge('sqlite');
        Http::preventStrayRequests();
    }

    public function test_missing_local_crm_and_automation_tables_are_reported_without_writes(): void
    {
        Schema::create('users', function (Blueprint $table): void { $table->id(); });
        Schema::create('leads', function (Blueprint $table): void { $table->id(); });
        $this->artisan('crm:hubspot-commercial-readiness')->assertExitCode(0)
            ->expectsOutputToContain('No hay tabla de snapshots de contactos')
            ->expectsOutputToContain('faltan las tablas de automatizaciones');
        $this->assertSame(0, DB::table('leads')->count());
        Http::assertNothingSent();
    }

    public function test_counts_local_contact_lead_client_duplicates_and_reviews_without_pii_or_mutations(): void
    {
        $this->createContactAndLeadSchema();
        DB::table('crm_hubspot_contacts')->insert([
            ['provider' => 'hubspot', 'external_id' => 'c-1', 'archived' => false],
            ['provider' => 'hubspot', 'external_id' => 'c-2', 'archived' => false],
            ['provider' => 'hubspot', 'external_id' => 'c-3', 'archived' => true],
        ]);
        DB::table('crm_object_associations')->insert([
            ['provider' => 'hubspot', 'from_object_type' => 'deals', 'from_external_id' => 'd-1', 'to_object_type' => 'contacts', 'to_external_id' => 'c-1', 'active' => true],
        ]);
        DB::table('users')->insert([
            ['id' => 1, 'hs_id' => 'c-1', 'email' => 'private@example.test'],
            ['id' => 2, 'hs_id' => 'c-2', 'email' => 'internal@example.test'],
        ]);
        DB::table('roles')->insert([['id' => 1, 'name' => 'Cliente', 'guard_name' => 'web'], ['id' => 2, 'name' => 'Staff', 'guard_name' => 'web']]);
        DB::table('model_has_roles')->insert([
            ['role_id' => 1, 'model_type' => \App\Models\User::class, 'model_id' => 1],
            ['role_id' => 2, 'model_type' => \App\Models\User::class, 'model_id' => 2],
        ]);
        DB::table('leads')->insert([
            ['id' => 1, 'hubspot_id' => 'c-2', 'email' => 'private@example.test', 'estado' => 'abierto'],
            ['id' => 2, 'hubspot_id' => 'c-2', 'email' => 'private@example.test', 'estado' => 'abierto'],
        ]);
        DB::table('crm_identity_reviews')->insert(['provider' => 'hubspot', 'object_type' => 'contacts', 'external_id' => 'c-2', 'status' => 'pending']);
        Schema::create('automation_rules', function (Blueprint $table): void {
            $table->id(); $table->string('name'); $table->text('description')->nullable(); $table->string('entity_type')->default('client');
            $table->string('trigger_type'); $table->string('trigger_event')->nullable(); $table->string('cron_expression')->nullable();
            $table->string('timezone')->default('UTC'); $table->json('trigger_config')->nullable(); $table->json('conditions')->nullable();
            $table->boolean('is_active')->default(true); $table->timestamp('last_scheduled_at')->nullable(); $table->unsignedBigInteger('created_by_user_id')->nullable(); $table->timestamps();
        });
        Schema::create('automation_actions', function (Blueprint $table): void {
            $table->id(); $table->unsignedBigInteger('automation_rule_id'); $table->unsignedSmallInteger('position')->default(0);
            $table->string('action_type'); $table->unsignedInteger('delay_minutes')->default(0); $table->json('config')->nullable();
            $table->boolean('is_active')->default(true); $table->timestamps();
        });
        DB::table('automation_rules')->insert(['id' => 7, 'name' => 'Private workflow', 'trigger_type' => 'event', 'trigger_event' => 'client.created', 'is_active' => true]);
        DB::table('automation_actions')->insert(['id' => 9, 'automation_rule_id' => 7, 'position' => 1, 'action_type' => 'create_task', 'is_active' => true]);

        $this->artisan('crm:hubspot-commercial-readiness')
            ->expectsOutputToContain('Snapshots de contactos activos')
            ->expectsOutputToContain('Contactos activos con asociación local a negocio')
            ->expectsOutputToContain('IDs presentes simultáneamente en leads y users')
            ->expectsOutputToContain('contactos_activos=2')
            ->expectsOutputToContain('contactos_con_negocio=1')
            ->expectsOutputToContain('contactos_sin_negocio=1')
            ->expectsOutputToContain('ids_cruzados_leads_users=1')
            ->expectsOutputToContain('grupos_ids_lead_duplicados=1')
            ->expectsOutputToContain('revisiones_pendientes=1')
            ->doesntExpectOutputToContain('private@example.test')
            ->doesntExpectOutputToContain('internal@example.test')
            ->assertExitCode(0);
        $this->assertSame(2, DB::table('leads')->count());
        $this->assertSame(1, DB::table('crm_identity_reviews')->count());
        $this->assertTrue((bool) DB::table('automation_rules')->where('id', 7)->value('is_active'));
        $this->assertFalse(Schema::hasTable('automation_runs'));
        Http::assertNothingSent();
    }

    public function test_local_workflow_export_preview_reports_supported_and_unknown_actions_without_importing(): void
    {
        $this->createContactAndLeadSchema();
        Schema::create('automation_rules', function (Blueprint $table): void {
            $table->id(); $table->string('name'); $table->string('entity_type')->default('client'); $table->string('trigger_type');
            $table->boolean('is_active')->default(true); $table->timestamps();
        });
        Schema::create('automation_actions', function (Blueprint $table): void {
            $table->id(); $table->unsignedBigInteger('automation_rule_id'); $table->string('action_type'); $table->boolean('is_active')->default(true); $table->timestamps();
        });
        $path = tempnam(sys_get_temp_dir(), 'hs-workflows-');
        file_put_contents($path, json_encode(['results' => [[
            'id' => 'wf-100', 'name' => 'Synthetic fixture', 'isEnabled' => true,
            'actions' => [['type' => 'CREATE_TASK'], ['type' => 'VENDOR_SPECIFIC_ACTION', 'config' => ['secret-like' => 'must-not-print']]],
        ], ['id' => 'wf-101', 'actions' => [['type' => 'CREATE_TASK']]], ['id' => 'wf-102', 'actions' => []], ['id' => "wf\n<error>FORGED</error>", 'actions' => [['type' => 'UNKNOWN']]], ['id' => [], 'actions' => [['type' => []]]]]], JSON_THROW_ON_ERROR));
        $originalHash = hash_file('sha256', $path);
        try {
            $this->artisan('crm:hubspot-commercial-readiness', ['--workflow-export' => $path])
                ->expectsOutputToContain('CREATE_TASK, VENDOR_SPECIFIC_ACTION')
                ->expectsOutputToContain('Acciones sin mapping local comprobado · wf-100: VENDOR_SPECIFIC_ACTION')
                ->expectsOutputToContain('Workflow wf-101: acciones candidatas; requiere revisión manual')
                ->expectsOutputToContain('Workflow wf-102: sin definición de acciones reconocible')
                ->expectsOutputToContain('Acciones sin mapping local comprobado · wf__error_FORGED__error_: UNKNOWN')
                ->expectsOutputToContain('Acciones sin mapping local comprobado · invalid_ID: UNKNOWN')
                ->expectsOutputToContain('Preview únicamente')
                ->doesntExpectOutputToContain('must-not-print')
                ->assertExitCode(0);
            $this->assertSame(0, DB::table('automation_rules')->count());
            $this->assertSame(0, DB::table('automation_actions')->count());
            $this->assertFalse(Schema::hasTable('automation_runs'));
            $this->assertSame($originalHash, hash_file('sha256', $path));
            Http::assertNothingSent();
        } finally {
            @unlink($path);
        }
    }

    public function test_missing_association_store_does_not_claim_contacts_are_lead_candidates(): void
    {
        $this->createContactAndLeadSchema();
        Schema::drop('crm_object_associations');
        DB::table('crm_hubspot_contacts')->insert(['provider' => 'hubspot', 'external_id' => 'c-unknown', 'archived' => false]);
        $this->artisan('crm:hubspot-commercial-readiness')
            ->expectsOutputToContain('no hay tabla de asociaciones')
            ->expectsOutputToContain('contactos_sin_negocio=no_disponible')
            ->assertExitCode(0);
        Http::assertNothingSent();
    }

    public function test_malformed_local_workflow_export_is_rejected_without_writes(): void
    {
        $this->createContactAndLeadSchema();
        Schema::create('automation_rules', function (Blueprint $table): void {
            $table->id(); $table->string('name'); $table->string('entity_type')->default('client'); $table->string('trigger_type');
            $table->boolean('is_active')->default(true); $table->timestamps();
        });
        Schema::create('automation_actions', function (Blueprint $table): void {
            $table->id(); $table->unsignedBigInteger('automation_rule_id'); $table->string('action_type'); $table->boolean('is_active')->default(true); $table->timestamps();
        });
        $path = tempnam(sys_get_temp_dir(), 'hs-bad-workflows-');
        file_put_contents($path, '{"results": [not-valid-json]');
        try {
            $this->artisan('crm:hubspot-commercial-readiness', ['--workflow-export' => $path])
                ->expectsOutputToContain('El archivo no contiene JSON válido')
                ->assertExitCode(0);
            $this->assertSame(0, DB::table('automation_rules')->count());
            $this->assertSame(0, DB::table('automation_actions')->count());
            Http::assertNothingSent();
        } finally {
            @unlink($path);
        }
    }

    private function createContactAndLeadSchema(): void
    {
        Schema::create('users', function (Blueprint $table): void { $table->id(); $table->string('hs_id')->nullable(); $table->string('email')->nullable(); });
        Schema::create('leads', function (Blueprint $table): void { $table->id(); $table->string('hubspot_id')->nullable(); $table->string('email')->nullable(); $table->string('estado')->default('abierto'); });
        Schema::create('crm_hubspot_contacts', function (Blueprint $table): void { $table->id(); $table->string('provider'); $table->string('external_id'); $table->boolean('archived')->default(false); });
        Schema::create('crm_object_associations', function (Blueprint $table): void {
            $table->id(); $table->string('provider'); $table->string('from_object_type'); $table->string('from_external_id');
            $table->string('to_object_type'); $table->string('to_external_id'); $table->boolean('active')->default(true);
        });
        Schema::create('crm_identity_reviews', function (Blueprint $table): void { $table->id(); $table->string('provider'); $table->string('object_type'); $table->string('external_id'); $table->string('status'); });
        Schema::create('roles', function (Blueprint $table): void { $table->id(); $table->string('name'); $table->string('guard_name'); });
        Schema::create('model_has_roles', function (Blueprint $table): void { $table->unsignedBigInteger('role_id'); $table->string('model_type'); $table->unsignedBigInteger('model_id'); });
    }
}
