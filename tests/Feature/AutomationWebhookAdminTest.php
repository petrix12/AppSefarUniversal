<?php

namespace Tests\Feature;

use App\Models\AutomationAction;
use App\Models\AutomationRule;
use App\Models\AutomationWebhookDelivery;
use App\Models\AutomationWebhookSource;
use App\Models\User;
use App\Services\AutomationWebhookService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class AutomationWebhookAdminTest extends TestCase
{
    private object $automationMigration;
    private object $webhookMigration;

    private string $passwordHash;

    protected function setUp(): void
    {
        parent::setUp();
        config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:', 'cache.default' => 'array']);
        DB::purge('sqlite');
        $this->passwordHash = bcrypt('not-used');
        Http::preventStrayRequests();
        Mail::fake();

        Schema::create('users', function (Blueprint $table): void {
            $table->id();
            $table->string('name');
            $table->string('email')->unique();
            $table->string('password')->nullable();
            $table->string('hs_id')->nullable();
            $table->unsignedBigInteger('owner_id')->nullable();
            $table->timestamps();
        });

        require_once database_path('migrations/2021_03_08_173429_create_permission_tables.php');
        (new \CreatePermissionTables())->up();
        Permission::findOrCreate('administrador');
        Role::findOrCreate('Administrador')->givePermissionTo('administrador');
        Role::findOrCreate('Empleado');
        Role::findOrCreate('Cliente');

        $this->automationMigration = require database_path('migrations/2026_08_27_100000_create_automation_engine_tables.php');
        $this->automationMigration->up();
        $this->webhookMigration = require database_path('migrations/2026_12_08_090000_create_automation_webhook_tables.php');
        $this->webhookMigration->up();
    }

    protected function tearDown(): void
    {
        $this->webhookMigration->down();
        $this->automationMigration->down();
        (new \CreatePermissionTables())->down();
        Schema::dropIfExists('users');
        DB::disconnect('sqlite');
        parent::tearDown();
    }

    private function user(string $role): User
    {
        $id = DB::table('users')->insertGetId([
            'name' => 'Test '.$role,
            'email' => uniqid('webhook-', true).'@example.test',
            'password' => $this->passwordHash,
        ]);
        $user = User::findOrFail($id);
        $user->syncRoles([$role]);
        return $user;
    }

    private function source(User $client, bool $enabled = false): AutomationWebhookSource
    {
        return AutomationWebhookSource::create([
            'name' => 'External CRM',
            'source_key' => str_repeat('w', 40),
            'secret' => 'admin-test-secret',
            'client_id' => $client->id,
            'allowed_events' => ['contact.updated'],
            'allowed_data_fields' => ['stage'],
            'is_enabled' => $enabled,
            'enabled_at' => $enabled ? now() : null,
        ]);
    }

    private function formPayload(int $clientId, array $extra = []): array
    {
        return array_merge([
            'name' => 'CRM integration',
            'client_id' => $clientId,
            'allowed_events_text' => "contact.updated\ncontact.created",
            'allowed_data_fields_text' => "stage\nscore",
        ], $extra);
    }

    public function test_guests_staff_and_mixed_client_admin_cannot_manage_webhook_sources(): void
    {
        $client = $this->user('Cliente');
        $this->get(route('admin.automation-webhooks.index'))->assertRedirect();

        $staff = $this->user('Empleado');
        $this->actingAs($staff)->get(route('admin.automation-webhooks.index'))->assertForbidden();

        $mixedClient = $this->user('Cliente');
        $mixedClient->givePermissionTo('administrador');
        $response = $this->actingAs($mixedClient)->get(route('admin.automation-webhooks.index'));
        $this->assertSame(403, $response->status(), (string) $response->headers->get('Location'));
        $this->post(route('admin.automation-webhooks.store'), $this->formPayload($client->id))->assertForbidden();
    }

    public function test_admin_creates_disabled_source_and_only_encrypted_secret_is_flashed(): void
    {
        $admin = $this->user('Administrador');
        $client = $this->user('Cliente');

        $response = $this->actingAs($admin)->post(route('admin.automation-webhooks.store'), $this->formPayload($client->id));

        $source = AutomationWebhookSource::firstOrFail();
        $ciphertext = DB::table('automation_webhook_sources')->where('id', $source->id)->value('secret');
        $flashedSecret = session()->get('one_time_secret');
        $this->assertFalse($source->is_enabled);
        $this->assertNull($source->enabled_at);
        $this->assertNotSame('admin-test-secret', $ciphertext);
        $this->assertNotSame($source->secret, $ciphertext);
        $this->assertIsString($flashedSecret);
        $this->assertNotSame($source->secret, $flashedSecret);
        $this->assertSame($source->secret, Crypt::decryptString($flashedSecret));
        $response->assertRedirect(route('admin.automation-webhooks.edit', $source));
        $response->assertSessionHas('success');
    }

    public function test_internal_account_cannot_be_assigned_as_a_webhook_client(): void
    {
        $admin = $this->user('Administrador');
        $internal = $this->user('Empleado');

        $this->actingAs($admin)
            ->post(route('admin.automation-webhooks.store'), $this->formPayload($internal->id))
            ->assertUnprocessable();

        $this->assertSame(0, AutomationWebhookSource::count());
    }

    public function test_admin_can_toggle_source_without_changing_client_roles_or_delivery_history(): void
    {
        $admin = $this->user('Administrador');
        $client = $this->user('Cliente');
        $source = $this->source($client);
        AutomationWebhookDelivery::create([
            'source_id' => $source->id,
            'event_id' => 'historic-event',
            'event_name' => 'contact.updated',
            'client_id_snapshot' => $client->id,
            'config_hash' => app(AutomationWebhookService::class)->configFingerprint($source),
            'payload_hash' => hash('sha256', 'historic-body'),
            'payload' => ['data' => ['stage' => 'historic']],
            'status' => 'processed',
            'processed_at' => now(),
        ]);
        $this->actingAs($admin);

        $this->patch(route('admin.automation-webhooks.update', $source), $this->formPayload($client->id, ['is_enabled' => 1]))
            ->assertRedirect();
        $this->assertTrue($source->fresh()->is_enabled);
        $this->assertNotNull($source->fresh()->enabled_at);
        $this->assertTrue($client->fresh()->hasRole('Cliente'));
        $this->assertSame(1, $source->deliveries()->count());

        $this->patch(route('admin.automation-webhooks.disable', $source))->assertRedirect();
        $this->assertFalse($source->fresh()->is_enabled);
        $this->assertNull($source->fresh()->enabled_at);
        $this->assertTrue($client->fresh()->hasRole('Cliente'));
        $this->assertDatabaseHas('automation_webhook_deliveries', ['source_id' => $source->id, 'event_id' => 'historic-event']);
    }

    public function test_paused_rule_dry_run_reports_would_run_false_without_writing_runs(): void
    {
        $admin = $this->user('Administrador');
        $client = $this->user('Cliente');
        $source = $this->source($client);
        $event = app(AutomationWebhookService::class)->eventName($source, 'contact.updated');
        $rule = AutomationRule::create([
            'name' => 'Paused external update',
            'entity_type' => 'client',
            'trigger_type' => AutomationRule::TRIGGER_EVENT,
            'trigger_event' => $event,
            'is_active' => false,
            'conditions' => ['all' => [['path' => 'webhook.data.stage', 'operator' => 'equals', 'value' => 'qualified']]],
        ]);
        AutomationAction::create([
            'automation_rule_id' => $rule->id,
            'position' => 0,
            'action_type' => 'create_task',
            'config' => ['title' => 'Follow up'],
        ]);

        $this->actingAs($admin)
            ->postJson(route('admin.automation-webhooks.dry-run', $source), [
                'event' => 'contact.updated',
                'data' => ['stage' => 'qualified'],
            ])
            ->assertOk()
            ->assertJsonPath('matches.0.is_active', false)
            ->assertJsonPath('matches.0.would_run', false);

        $this->assertSame(0, DB::table('automation_runs')->count());
    }

    public function test_event_builder_prefills_a_paused_rule_without_actions(): void
    {
        $admin = $this->user('Administrador');
        $source = $this->source($this->user('Cliente'));
        $event = app(AutomationWebhookService::class)->eventName($source, 'contact.updated');

        $response = $this->actingAs($admin)->get(route('automations.create', ['event' => $event]));

        $response->assertOk()->assertSee($event)->assertSee('name="actions_json"', false);
        $document = new \DOMDocument();
        @$document->loadHTML($response->getContent());
        $xpath = new \DOMXPath($document);
        $this->assertSame(0, $xpath->query('//input[@id="is_active"]/@checked')->length);
        $this->assertSame('[]', trim($document->getElementById('actions-json')->textContent));
    }
    public function test_visual_templates_and_catalog_do_not_activate_or_expose_secrets(): void
    {
        $admin = $this->user('Administrador');
        $source = $this->source($this->user('Cliente'));
        foreach (['stage-followup', 'date-reminder'] as $preset) {
            $this->actingAs($admin)->get(route('automations.create', ['preset' => $preset]))
                ->assertOk()->assertSee('flow-world')->assertSee('flow-panel')
                ->assertDontSee('admin-test-secret');
        }
        $this->assertSame(0, AutomationRule::count());
        $this->assertFalse($source->fresh()->is_enabled);
    }

    public function test_visual_editor_preserves_advanced_values_and_listing_filters(): void
    {
        $admin = $this->user('Administrador');
        $conditions = ['all' => [['path'=>'field.new_value','operator'=>'in','value'=>[false, 0, '0']]]];
        $config = ['title'=>'Legacy notice','recipient'=>'user','user_id'=>$admin->id,'send_email'=>true,'store_in_app'=>false,'category'=>'custom','extra'=>['keep'=>true]];
        $rule = AutomationRule::create(['name'=>'Existing flow','entity_type'=>'client','trigger_type'=>'event','trigger_event'=>'client.field_changed','timezone'=>'America/Caracas','conditions'=>$conditions,'is_active'=>false]);
        AutomationAction::create(['automation_rule_id'=>$rule->id,'position'=>0,'action_type'=>'notify_user','delay_minutes'=>120,'config'=>$config,'is_active'=>true]);
        $response = $this->actingAs($admin)->get(route('automations.edit',$rule))->assertOk();
        $doc = new \DOMDocument();
        @$doc->loadHTML($response->getContent());
        $this->assertSame($config, json_decode($doc->getElementById('actions-json')->textContent,true)[0]['config']);
        $this->put(route('automations.update', $rule), [
            'name'=>'Existing flow', 'entity_type'=>'client', 'trigger_type'=>'event',
            'trigger_event'=>'client.field_changed', 'timezone'=>'America/Caracas',
            'trigger_config_json'=>'{}', 'conditions_json'=>json_encode($conditions),
            'actions_json'=>json_encode([['type'=>'notify_user','delay_minutes'=>120,'config'=>$config]]),
        ])->assertRedirect();
        $this->assertSame($conditions, $rule->fresh()->conditions);
        $this->assertSame($config, $rule->actions()->where('is_active', true)->first()->config);
        $this->get(route('automations.index',['state'=>'paused','q'=>'Existing']))->assertOk()->assertSee('Existing flow')->assertSee('Abrir flujo')->assertDontSee('Eliminar');
        $this->get(route('automations.index',['state'=>'active']))->assertOk()->assertDontSee('Existing flow');
    }

    public function test_client_picker_only_exposes_names_to_internal_admins(): void
    {
        $admin = $this->user('Administrador');
        $client = $this->user('Cliente');
        $this->actingAs($admin)->getJson(route('automations.clients',['q'=>'Test']))->assertOk()
            ->assertExactJson(['data'=>[['id'=>$client->id,'name'=>$client->name]]]);
        $this->actingAs($this->user('Empleado'))->getJson(route('automations.clients',['q'=>'Test']))->assertForbidden();
        $client->givePermissionTo('administrador');
        $this->actingAs($client)->getJson(route('automations.clients',['q'=>'Test']))->assertForbidden();
    }

    public function test_editor_catalog_loads_real_field_and_workflow_options(): void
    {
        Schema::create('custom_field_definitions', function (Blueprint $table): void {
            $table->id(); $table->string('entity_type'); $table->string('key'); $table->string('label');
            $table->string('data_type'); $table->text('options')->nullable();
            $table->boolean('is_active')->default(true); $table->integer('sort_order')->default(0);
        });
        Schema::create('workflow_boards', function (Blueprint $table): void {
            $table->id(); $table->string('name'); $table->boolean('is_active')->default(true);
        });
        Schema::create('workflow_stages', function (Blueprint $table): void {
            $table->id(); $table->unsignedBigInteger('workflow_board_id'); $table->string('name');
            $table->boolean('is_active')->default(true); $table->integer('sort_order')->default(0);
        });
        try {
            DB::table('custom_field_definitions')->insert(['entity_type'=>'client','key'=>'deadline','label'=>'Vencimiento','data_type'=>'date']);
            $boardId = DB::table('workflow_boards')->insertGetId(['name'=>'Seguimiento']);
            DB::table('workflow_stages')->insert(['workflow_board_id'=>$boardId,'name'=>'Revisión']);
            $this->actingAs($this->user('Administrador'))->get(route('automations.create'))->assertOk()
                ->assertViewHas('catalog', fn ($catalog) => $catalog['fields'][0]['label'] === 'Vencimiento' && $catalog['boards'][0]['name'] === 'Seguimiento' && $catalog['boards'][0]['stages'][0]['name'] === 'Revisión');
        } finally {
            Schema::drop('workflow_stages');
            Schema::drop('workflow_boards');
            Schema::drop('custom_field_definitions');
        }
    }

}
