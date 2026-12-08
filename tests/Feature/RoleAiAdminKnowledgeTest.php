<?php

namespace Tests\Feature;

use App\Models\RoleAiAssistant;
use App\Models\RoleAiKnowledgeEntry;
use App\Models\User;
use App\Support\TreenaRoleKnowledge;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class RoleAiAdminKnowledgeTest extends TestCase
{
    private User $admin;

    private User $client;

    private User $mixed;

    private RoleAiAssistant $assistant;

    private RoleAiAssistant $clientAssistant;

    protected function setUp(): void
    {
        parent::setUp();
        config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:']);
        DB::purge('sqlite');
        Http::preventStrayRequests();
        Mail::fake();
        $this->createSchema();

        if (! class_exists(\CreatePermissionTables::class)) {
            require_once database_path('migrations/2021_03_08_173429_create_permission_tables.php');
        }
        (new \CreatePermissionTables())->up();

        $adminRole = Role::create(['name' => 'Administrador', 'guard_name' => 'web']);
        Role::create(['name' => 'Cliente', 'guard_name' => 'web']);
        $salesRole = Role::create(['name' => 'Ventas', 'guard_name' => 'web']);
        $permission = Permission::create(['name' => 'administrador', 'guard_name' => 'web']);
        $adminRole->givePermissionTo($permission);

        $this->admin = $this->user('admin@example.test', [$adminRole]);
        $this->client = $this->user('client@example.test', [Role::findByName('Cliente')]);
        $this->mixed = $this->user('mixed@example.test', [$adminRole, Role::findByName('Cliente')]);
        $this->assistant = RoleAiAssistant::create([
            'role_id' => $salesRole->id,
            'name' => 'Asistente Ventas',
            'instructions' => 'Ayuda al equipo de ventas.',
            'is_active' => true,
            'training_enabled' => true,
        ]);
        $this->clientAssistant = RoleAiAssistant::create([
            'role_id' => Role::findByName('Cliente')->id,
            'name' => 'Asistente Cliente',
            'instructions' => 'No debe estar disponible.',
            'is_active' => true,
            'training_enabled' => true,
        ]);
    }

    protected function tearDown(): void
    {
        foreach (['role_ai_knowledge_entries', 'role_ai_assistants', 'model_has_roles', 'role_has_permissions', 'model_has_permissions', 'roles', 'permissions', 'users'] as $table) {
            Schema::dropIfExists($table);
        }
        parent::tearDown();
    }

    public function test_admin_can_add_active_role_context_with_audit_metadata(): void
    {
        $response = $this->actingAs($this->admin)
            ->from(route('admin.role-ai-assistants.show', $this->assistant))
            ->post(route('admin.role-ai-assistants.knowledge.store', $this->assistant), [
                'title' => 'Proceso de bienvenida',
                'content' => 'El equipo confirma la recepción y agenda la primera llamada dentro de un día hábil.',
            ]);

        $response->assertRedirect(route('admin.role-ai-assistants.show', $this->assistant))
            ->assertSessionHas('success');
        $entry = RoleAiKnowledgeEntry::query()->sole();
        $this->assertSame($this->assistant->id, $entry->assistant_id);
        $this->assertSame($this->admin->id, $entry->user_id);
        $this->assertSame('Proceso de bienvenida', $entry->title);
        $this->assertSame('active', $entry->status);
        $this->assertSame(['source' => 'admin_training'], $entry->metadata);
        Http::assertNothingSent();
        Mail::assertNothingOutgoing();
    }

    public function test_context_validation_rejects_empty_and_too_short_content(): void
    {
        $response = $this->actingAs($this->admin)->from('/admin/role-ai-assistants')
            ->post(route('admin.role-ai-assistants.knowledge.store', $this->assistant), [
                'title' => '', 'content' => 'corto',
            ]);

        $response->assertRedirect('/admin/role-ai-assistants')->assertSessionHasErrors(['title', 'content']);
        $this->assertDatabaseCount('role_ai_knowledge_entries', 0);
    }

    public function test_client_account_is_forbidden(): void
    {
        $payload = ['title' => 'Contexto', 'content' => 'Contenido suficientemente largo para validación.'];

        $this->actingAs($this->client)
            ->post(route('admin.role-ai-assistants.knowledge.store', $this->assistant), $payload)
            ->assertForbidden();

        $this->assertDatabaseCount('role_ai_knowledge_entries', 0);
        Http::assertNothingSent();
        Mail::assertNothingOutgoing();
    }

    public function test_mixed_admin_client_account_is_forbidden(): void
    {
        $payload = ['title' => 'Contexto', 'content' => 'Contenido suficientemente largo para validación.'];
        $response = $this->actingAs($this->mixed)
            ->post(route('admin.role-ai-assistants.knowledge.store', $this->assistant), $payload);

        $response->assertForbidden();

        $this->assertDatabaseCount('role_ai_knowledge_entries', 0);
        Http::assertNothingSent();
        Mail::assertNothingOutgoing();
    }

    public function test_client_role_assistant_returns_not_found_even_for_an_admin(): void
    {
        $this->actingAs($this->admin)
            ->post(route('admin.role-ai-assistants.knowledge.store', $this->clientAssistant), [
                'title' => 'Contexto', 'content' => 'Contenido suficientemente largo para validación.',
            ])
            ->assertNotFound();

        $this->assertDatabaseCount('role_ai_knowledge_entries', 0);
        Http::assertNothingSent();
        Mail::assertNothingOutgoing();
    }

    public function test_admin_can_install_bundled_guide_for_the_current_assistant_without_replacing_assistant_settings(): void
    {
        $this->assistant->update(['model' => 'configured/model', 'is_active' => false, 'training_enabled' => false]);

        $this->actingAs($this->admin)
            ->from(route('admin.role-ai-assistants.show', $this->assistant))
            ->post(route('admin.role-ai-assistants.knowledge.bundle', $this->assistant))
            ->assertRedirect(route('admin.role-ai-assistants.show', $this->assistant))
            ->assertSessionHas('success');

        $this->assertDatabaseCount('role_ai_knowledge_entries', count(TreenaRoleKnowledge::entries()['Ventas']));
        $this->assertDatabaseHas('role_ai_assistants', [
            'id' => $this->assistant->id,
            'model' => 'configured/model',
            'is_active' => false,
            'training_enabled' => false,
        ]);
        Http::assertNothingSent();
        Mail::assertNothingOutgoing();
    }

    public function test_external_client_and_mixed_accounts_cannot_install_bundled_guide(): void
    {
        $url = route('admin.role-ai-assistants.knowledge.bundle', $this->assistant);
        $this->actingAs($this->client)->from('/admin/role-ai-assistants')
            ->post($url)->assertForbidden();
        $this->actingAs($this->mixed)->from('/admin/role-ai-assistants')
            ->post($url)->assertRedirect();

        $this->assertDatabaseCount('role_ai_knowledge_entries', 0);
        Http::assertNothingSent();
        Mail::assertNothingOutgoing();
    }

    public function test_bundled_guide_endpoint_rejects_unknown_roles(): void
    {
        $unknownRole = Role::create(['name' => 'Rol sin paquete', 'guard_name' => 'web']);
        $unknownAssistant = RoleAiAssistant::create([
            'role_id' => $unknownRole->id,
            'name' => 'Asistente desconocido',
            'instructions' => 'Conservar esto.',
            'is_active' => true,
            'training_enabled' => true,
        ]);

        $this->actingAs($this->admin)
            ->post(route('admin.role-ai-assistants.knowledge.bundle', $unknownAssistant))
            ->assertNotFound();

        $this->assertDatabaseCount('role_ai_knowledge_entries', 0);
        Http::assertNothingSent();
        Mail::assertNothingOutgoing();
    }

    private function user(string $email, array $roles): User
    {
        $id = DB::table('users')->insertGetId([
            'name' => $email,
            'email' => $email,
            'password' => bcrypt('password'),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $user = User::query()->findOrFail($id);
        $user->syncRoles($roles);

        return $user;
    }

    private function createSchema(): void
    {
        Schema::create('users', function (Blueprint $table): void {
            $table->id();
            $table->string('name');
            $table->string('email')->unique();
            $table->string('password');
            $table->rememberToken();
            $table->timestamps();
        });
        Schema::create('role_ai_assistants', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('role_id');
            $table->string('name');
            $table->string('model')->nullable();
            $table->text('instructions')->nullable();
            $table->boolean('is_active')->default(true);
            $table->boolean('training_enabled')->default(true);
            $table->unsignedBigInteger('created_by')->nullable();
            $table->timestamps();
        });
        Schema::create('role_ai_knowledge_entries', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('assistant_id');
            $table->unsignedBigInteger('user_id')->nullable();
            $table->string('title')->nullable();
            $table->text('content');
            $table->string('status')->default('active');
            $table->json('metadata')->nullable();
            $table->timestamps();
        });
    }
}
