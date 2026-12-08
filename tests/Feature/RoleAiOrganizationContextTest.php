<?php

namespace Tests\Feature;

use App\Http\Controllers\AdminRoleAiAssistantController;
use App\Models\RoleAiAssistant;
use App\Models\User;
use App\Services\RoleAiAssistantService;
use App\Models\RoleAiChatSession;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class RoleAiOrganizationContextTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:']);
        DB::purge('sqlite');
        Http::preventStrayRequests();
        Mail::fake();
        $this->createBaseSchema();
    }

    protected function tearDown(): void
    {
        foreach (['role_ai_chat_sessions', 'organization_positions', 'ai_process_settings', 'role_ai_knowledge_entries', 'role_ai_assistants', 'model_has_roles', 'roles', 'users'] as $table) {
            Schema::dropIfExists($table);
        }
        parent::tearDown();
    }

    public function test_only_the_account_linked_to_a_non_vacant_position_gets_its_organization_and_screen_context_is_ephemeral(): void
    {
        $userId = $this->user('Ana');
        $otherId = $this->user('Bruno');
        $unlinkedId = $this->user('Erika');
        $bossId = $this->position('Dirección Comercial', 'Nombre anterior', 'Comercial', $this->user('Clara Jefa'));
        $secondaryBossId = $this->position('Dirección de Operaciones', 'Nombre anterior', 'Operaciones', $this->user('Diana Jefa'));
        $positionId = $this->position('Gerente de Ventas', 'Ana', 'Ventas', $userId, $bossId);
        DB::table('organization_positions')->where('id', $positionId)->update(['secondary_reports_to_id' => $secondaryBossId]);
        $this->position('Especialista Legal', 'Bruno', 'Legal', $otherId);
        $assistant = $this->assistant();

        $prompt = $this->prompt($assistant, $this->makeUser($userId, 'Ana'), 'resume actividad', 'SCREEN-CURRENT-DATA-923');
        $otherPrompt = $this->prompt($assistant, $this->makeUser($unlinkedId, 'Erika'), 'resume actividad');

        $this->assertStringContainsString('Cargo: Gerente de Ventas', $prompt);
        $this->assertStringContainsString('Area: Ventas', $prompt);
        $this->assertStringContainsString('Jefatura principal: Clara Jefa — Dirección Comercial', $prompt);
        $this->assertStringContainsString('Jefatura secundaria: Diana Jefa — Dirección de Operaciones', $prompt);
        $this->assertStringNotContainsString('Especialista Legal', $prompt);
        $this->assertStringNotContainsString('Bruno', $prompt);
        $this->assertStringNotContainsString('bruno@example.test', $prompt);
        $this->assertStringContainsString('SCREEN-CURRENT-DATA-923', $prompt);
        $this->assertStringContainsString('No es memoria', $prompt);
        $this->assertStringNotContainsString('Gerente de Ventas', $otherPrompt);
        $this->assertStringNotContainsString('Especialista Legal', $otherPrompt);
        $this->assertStringContainsString('Cargo no vinculado al organigrama', $otherPrompt);
        $this->assertNotSame($bossId, $positionId);
    }

    public function test_a_vacant_position_does_not_supply_organization_context(): void
    {
        $userId = $this->user('Vacant account');
        $this->position('Cargo vacante', 'No asignado', 'Operaciones', null, null, true);

        $prompt = $this->prompt($this->assistant(), $this->makeUser($userId, 'Vacant account'));

        $this->assertStringContainsString('Cargo no vinculado al organigrama', $prompt);
        $this->assertStringNotContainsString('Operaciones', $prompt);
    }

    public function test_missing_organization_table_is_reported_without_failing_the_prompt(): void
    {
        Schema::drop('organization_positions');

        $prompt = $this->prompt($this->assistant(), $this->makeUser(42, 'Unlinked'));

        $this->assertStringContainsString('Cargo no vinculado al organigrama', $prompt);
    }

    public function test_position_is_used_when_legacy_schema_has_no_is_vacant_column(): void
    {
        Schema::drop('organization_positions');
        $this->createPositionsTable(withVacancyColumn: false);
        $userId = $this->user('Legacy account');
        $this->position('Analista', 'Legacy account', 'Finanzas', $userId);

        $prompt = $this->prompt($this->assistant(), $this->makeUser($userId, 'Legacy account'));

        $this->assertStringContainsString('Cargo: Analista', $prompt);
        $this->assertStringContainsString('Area: Finanzas', $prompt);
    }

    public function test_screen_context_is_sent_for_the_current_reply_but_never_saved_in_session_history(): void
    {
        Schema::create('role_ai_chat_sessions', function (Blueprint $table): void {
            $table->id(); $table->unsignedBigInteger('assistant_id'); $table->unsignedBigInteger('user_id');
            $table->string('session_id')->unique(); $table->json('messages'); $table->timestamp('expires_at')->nullable(); $table->timestamps();
        });
        $roleId = DB::table('roles')->insertGetId(['name' => 'Ventas', 'guard_name' => 'web']);
        $assistantId = DB::table('role_ai_assistants')->insertGetId([
            'role_id' => $roleId, 'name' => 'Asistente Ventas', 'instructions' => 'Ayuda al equipo.',
            'is_active' => true, 'training_enabled' => true, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $userId = $this->user('Ana');
        $assistant = RoleAiAssistant::findOrFail($assistantId);
        $session = RoleAiChatSession::create([
            'assistant_id' => $assistantId, 'user_id' => $userId, 'session_id' => 'screen-context-test',
            'messages' => [], 'expires_at' => now()->addHour(),
        ]);
        $screenMarker = 'SCREEN-ONLY-EPHEMERAL-DATA-637';
        config(['services.openrouter.key' => 'test-key']);
        Http::fake(['*' => Http::response(['choices' => [['message' => ['content' => 'Respuesta de prueba.']]]], 200)]);

        app(RoleAiAssistantService::class)->reply($session, $this->makeUser($userId, 'Ana'), 'Resume esta pantalla.', $screenMarker);

        Http::assertSent(fn ($request) => str_contains(json_encode($request['messages']), $screenMarker));
        $storedMessages = json_encode($session->fresh()->messages);
        $this->assertStringNotContainsString($screenMarker, $storedMessages);
        $this->assertSame('Resume esta pantalla.', $session->fresh()->messages[0]['content']);
    }

    public function test_admin_account_list_includes_position_or_clear_unlinked_status_without_n_plus_one(): void
    {
        $roleId = DB::table('roles')->insertGetId(['name' => 'Ventas', 'guard_name' => 'web']);
        $linkedId = $this->user('Ana');
        $unlinkedId = $this->user('Bruno');
        $this->assignRole($roleId, $linkedId);
        $this->assignRole($roleId, $unlinkedId);
        $positionId = $this->position('Gerente de Ventas', 'Ana', 'Ventas', $linkedId);
        DB::table('role_ai_assistants')->insert([
            'id' => 8, 'role_id' => $roleId, 'name' => 'Asistente Ventas', 'model' => null,
            'instructions' => 'Ayuda', 'is_active' => true, 'training_enabled' => false,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        $view = app(AdminRoleAiAssistantController::class)->show(RoleAiAssistant::findOrFail(8));
        $users = $view->getData()['accessUsers']->keyBy('id');

        $this->assertSame($positionId, $users[$linkedId]->organization_position->id);
        $this->assertSame('Gerente de Ventas', $users[$linkedId]->organization_position->title);
        $this->assertNull($users[$unlinkedId]->organization_position);
    }

    private function prompt(RoleAiAssistant $assistant, User $user, string $message = 'consulta', ?string $screen = null): string
    {
        $method = new \ReflectionMethod(RoleAiAssistantService::class, 'buildSystemPrompt');

        return $method->invoke(app(RoleAiAssistantService::class), $assistant, $user, $message, $screen);
    }

    private function assistant(): RoleAiAssistant
    {
        $assistant = new RoleAiAssistant(['name' => 'Asistente Ventas', 'instructions' => 'Responde con cuidado.']);
        $assistant->id = 8;
        $assistant->setRelation('role', new Role(['name' => 'Ventas', 'guard_name' => 'web']));

        return $assistant;
    }

    private function makeUser(int $id, string $name): User
    {
        $user = new User(['name' => $name]);
        $user->id = $id;

        return $user;
    }

    private function user(string $name): int
    {
        return DB::table('users')->insertGetId([
            'name' => $name, 'email' => strtolower(str_replace(' ', '.', $name)).'@example.test',
        ]);
    }

    private function assignRole(int $roleId, int $userId): void
    {
        DB::table('model_has_roles')->insert(['role_id' => $roleId, 'model_type' => User::class, 'model_id' => $userId]);
    }

    private function position(string $title, string $name, string $department, ?int $userId, ?int $managerId = null, bool $vacant = false): int
    {
        $attributes = [
            'key' => strtolower(str_replace(' ', '-', $title)).'-'.uniqid(), 'title' => $title,
            'employee_name' => $name, 'department' => $department, 'user_id' => $userId,
            'reports_to_id' => $managerId, 'secondary_reports_to_id' => null,
            'sort_order' => 0, 'created_at' => now(), 'updated_at' => now(),
        ];
        if (Schema::hasColumn('organization_positions', 'is_vacant')) {
            $attributes['is_vacant'] = $vacant;
        }

        return (int) DB::table('organization_positions')->insertGetId($attributes);
    }

    private function createBaseSchema(): void
    {
        Schema::create('users', function (Blueprint $table): void { $table->id(); $table->string('name'); $table->string('email')->nullable(); });
        Schema::create('roles', function (Blueprint $table): void { $table->id(); $table->string('name'); $table->string('guard_name'); });
        Schema::create('model_has_roles', function (Blueprint $table): void { $table->unsignedBigInteger('role_id'); $table->string('model_type'); $table->unsignedBigInteger('model_id'); });
        Schema::create('role_ai_assistants', function (Blueprint $table): void { $table->id(); $table->unsignedBigInteger('role_id')->nullable(); $table->string('name'); $table->string('model')->nullable(); $table->text('instructions')->nullable(); $table->boolean('is_active')->default(false); $table->boolean('training_enabled')->default(false); $table->unsignedBigInteger('created_by')->nullable(); $table->timestamps(); });
        Schema::create('role_ai_knowledge_entries', function (Blueprint $table): void { $table->id(); $table->unsignedBigInteger('assistant_id'); $table->unsignedBigInteger('user_id')->nullable(); $table->string('title')->nullable(); $table->text('content')->nullable(); $table->string('status'); $table->json('metadata')->nullable(); $table->timestamps(); });
        Schema::create('ai_process_settings', function (Blueprint $table): void { $table->id(); $table->string('process')->unique(); $table->string('model'); $table->json('fallback_models')->nullable(); $table->unsignedSmallInteger('timeout_seconds')->default(60); $table->unsignedInteger('max_tokens')->default(700); $table->unsignedBigInteger('updated_by')->nullable(); $table->timestamps(); });
        $this->createPositionsTable();
    }

    private function createPositionsTable(bool $withVacancyColumn = true): void
    {
        Schema::create('organization_positions', function (Blueprint $table) use ($withVacancyColumn): void {
            $table->id(); $table->string('key'); $table->string('title'); $table->string('employee_name'); $table->string('department');
            $table->unsignedBigInteger('user_id')->nullable(); $table->unsignedBigInteger('reports_to_id')->nullable();
            $table->unsignedBigInteger('secondary_reports_to_id')->nullable();
            if ($withVacancyColumn) { $table->boolean('is_vacant')->default(false); }
            $table->unsignedInteger('sort_order')->default(0); $table->timestamps();
        });
    }
}
