<?php

namespace Tests\Feature;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schema;
use App\Models\RoleAiAssistant;
use Spatie\Permission\Models\Role;
use App\Support\TreenaRoleKnowledge;
use Tests\TestCase;

class TreenaRoleKnowledgeCommandTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        Mail::fake();
        config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:']);
        DB::purge('sqlite');

        Schema::create('roles', function (Blueprint $table): void {
            $table->id();
            $table->string('name');
            $table->string('guard_name')->default('web');
            $table->timestamps();
        });
        Schema::create('role_ai_assistants', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('role_id');
            $table->string('name');
            $table->string('model')->nullable();
            $table->text('instructions')->nullable();
            $table->boolean('is_active')->default(false);
            $table->boolean('training_enabled')->default(false);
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

        foreach (array_keys(TreenaRoleKnowledge::entries()) as $name) {
            $role = Role::create(['name' => $name, 'guard_name' => 'web']);
            RoleAiAssistant::create([
                'role_id' => $role->id,
                'name' => 'Asistente ' . $name,
                'instructions' => 'Instrucciones existentes.',
                'is_active' => true,
                'training_enabled' => true,
            ]);
        }
        Role::create(['name' => 'Cliente', 'guard_name' => 'web']);
    }

    protected function tearDown(): void
    {
        foreach (['role_ai_knowledge_entries', 'role_ai_assistants', 'roles'] as $table) {
            Schema::dropIfExists($table);
        }
        parent::tearDown();
    }

    public function test_default_run_previews_without_creating_assistants_or_knowledge(): void
    {
        $this->artisan('role-ai:install-treena-knowledge')
            ->expectsOutput('Previsualización; no se hicieron cambios:')
            ->assertExitCode(0);

        $this->assertDatabaseCount('role_ai_assistants', 18);
        $this->assertDatabaseCount('role_ai_knowledge_entries', 0);
    }

    public function test_command_stops_with_clear_message_when_knowledge_schema_is_missing(): void
    {
        Schema::drop('role_ai_knowledge_entries');

        $this->artisan('role-ai:install-treena-knowledge')
            ->expectsOutput('Falta la tabla requerida role_ai_knowledge_entries; no se hicieron cambios.')
            ->assertExitCode(1);

        $this->assertDatabaseCount('role_ai_assistants', 18);
        Http::assertNothingSent();
        Mail::assertNothingOutgoing();
    }

    public function test_explicit_local_install_is_idempotent_and_excludes_client_role(): void
    {
        $salesAssistant = RoleAiAssistant::where('role_id', Role::where('name', 'Ventas')->value('id'))->firstOrFail();
        $salesAssistant->update(['model' => 'configured/model', 'is_active' => false, 'training_enabled' => false]);

        $this->artisan('role-ai:install-treena-knowledge', ['--apply' => true])->assertExitCode(0);
        $count = DB::table('role_ai_knowledge_entries')->count();
        $entriesPerRole = count(TreenaRoleKnowledge::entries()['Admin']);
        $this->assertSame(18 * $entriesPerRole, $count);

        $genealogistId = Role::where('name', 'Genealogista')->value('id');
        $assistantId = RoleAiAssistant::where('role_id', $genealogistId)->value('id');
        $archived = DB::table('role_ai_knowledge_entries')->where('assistant_id', $assistantId)->first();
        DB::table('role_ai_knowledge_entries')->where('id', $archived->id)->update(['status' => 'archived']);

        $humanContent = 'Nota manual local que el instalador debe conservar.';
        DB::table('role_ai_knowledge_entries')->insert([
            'assistant_id' => $assistantId,
            'title' => 'Nota manual',
            'content' => $humanContent,
            'status' => 'active',
            'metadata' => json_encode(['source' => 'admin_training']),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->assertSame(18, count(TreenaRoleKnowledge::entries()));
        $this->assertSame(TreenaRoleKnowledge::internalRoleNames(), array_slice(array_keys(TreenaRoleKnowledge::entries()), 0, 9));
        foreach (array_slice(array_keys(TreenaRoleKnowledge::entries()), 9) as $externalRole) {
            $externalKnowledge = collect(TreenaRoleKnowledge::entries()[$externalRole])->pluck('content')->implode(' ');
            $this->assertStringContainsString('rol externo', $externalKnowledge);
        }

        $this->artisan('role-ai:install-treena-knowledge', ['--apply' => true])->assertExitCode(0);

        $this->assertDatabaseCount('role_ai_knowledge_entries', $count + 1);
        $this->assertDatabaseHas('role_ai_knowledge_entries', ['id' => $archived->id, 'status' => 'archived']);
        $this->assertDatabaseHas('role_ai_knowledge_entries', ['assistant_id' => $assistantId, 'title' => 'Nota manual', 'content' => $humanContent, 'status' => 'active']);
        $this->assertDatabaseMissing('role_ai_assistants', ['role_id' => Role::where('name', 'Cliente')->value('id')]);
        $this->assertDatabaseCount('roles', 19);
        $this->assertDatabaseHas('role_ai_assistants', [
            'id' => $salesAssistant->id,
            'model' => 'configured/model',
            'is_active' => false,
            'training_enabled' => false,
        ]);
        Http::assertNothingSent();
        Mail::assertNothingOutgoing();
    }

    public function test_bundle_contains_exact_internal_and_external_role_sets_without_inventing_roles(): void
    {
        $entries = TreenaRoleKnowledge::entries();
        $this->assertSame([
            'Admin', 'Administrador', 'Analista', 'ATC',
            'Coord. de Nacionalidad y Genealogía', 'Documentalista',
            'Genealogista', 'Produccion', 'Ventas',
        ], TreenaRoleKnowledge::internalRoleNames());
        $this->assertSame(18, count($entries));

        foreach (array_slice(array_keys($entries), 9) as $externalRole) {
            $externalKnowledge = collect($entries[$externalRole])->pluck('content')->implode(' ');
            $this->assertStringContainsString('rol externo', $externalKnowledge);
            $this->assertSame($entries['BadellLaw'], $entries[$externalRole]);
        }

        Role::create(['name' => 'Rol no incluido', 'guard_name' => 'web']);
        $this->artisan('role-ai:install-treena-knowledge', ['--apply' => true])->assertExitCode(0);

        $this->assertDatabaseMissing('role_ai_assistants', ['role_id' => Role::where('name', 'Rol no incluido')->value('id')]);
        Http::assertNothingSent();
        Mail::assertNothingOutgoing();
    }

    public function test_apply_does_not_create_an_assistant_when_a_configured_role_has_none(): void
    {
        $roleId = Role::where('name', 'Admin')->value('id');
        RoleAiAssistant::where('role_id', $roleId)->delete();

        $this->artisan('role-ai:install-treena-knowledge', ['--apply' => true])->assertExitCode(0);

        $this->assertDatabaseMissing('role_ai_assistants', ['role_id' => $roleId]);
        $this->assertSame(18 * count(TreenaRoleKnowledge::entries()['Admin']) - count(TreenaRoleKnowledge::entries()['Admin']), DB::table('role_ai_knowledge_entries')->count());
        Http::assertNothingSent();
        Mail::assertNothingOutgoing();
    }

    public function test_apply_is_rejected_outside_local_or_testing(): void
    {
        app()->detectEnvironment(fn () => 'production');

        $this->artisan('role-ai:install-treena-knowledge', ['--apply' => true])
            ->expectsOutput('La instalación solo se permite en entornos local o testing.')
            ->assertExitCode(1);

        $this->assertDatabaseCount('role_ai_assistants', 18);
        $this->assertDatabaseCount('role_ai_knowledge_entries', 0);
    }
}
