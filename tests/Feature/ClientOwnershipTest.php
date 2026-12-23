<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\ClientOwnershipService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\{Http, Mail, Queue};
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class ClientOwnershipTest extends TestCase
{
    use \Tests\Concerns\RegistrationSchema;

    protected function setUp(): void
    {
        parent::setUp();
        config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:', 'cache.default' => 'array']);
        DB::purge('sqlite');
        Http::preventStrayRequests(); Mail::fake(); Queue::fake();
        $this->withoutMiddleware(\App\Http\Middleware\AuditRequests::class);
        $this->createRegistrationSchema();
        foreach (['Cliente', 'Administrador', 'Ventas'] as $name) Role::findOrCreate($name, 'web');
        Permission::findOrCreate('crud.users.index');
        Schema::table('users', function (Blueprint $table) {
            foreach (['owner_id', 'hubspot_owner_id', 'last_task_reassigned_at', 'task_reassignment_locked_at',
                'task_reassignment_locked_owner_id', 'task_reassignment_locked_hubspot_owner_id'] as $column) {
                if (! Schema::hasColumn('users', $column)) $table->string($column)->nullable();
            }
        });
        $this->artisan('migrate', ['--path' => [
            'database/migrations/2026_03_05_164004_create_hubspot_owners_table.php',
            'database/migrations/2026_03_05_164053_create_hubspot_owner_user_table.php',
            'database/migrations/2026_09_29_090000_create_user_change_audits_table.php',
        ]])->assertSuccessful();
        Schema::create('negocios', function (Blueprint $table) {
            $table->id(); $table->unsignedBigInteger('user_id'); $table->string('hubspot_owner_id')->nullable();
        });
    }

    public function test_manual_assignment_updates_client_and_business_with_active_hubspot_owner(): void
    {
        [$client, $advisor] = $this->seedOwner();
        DB::table('negocios')->insert(['user_id' => $client->id, 'hubspot_owner_id' => 'old']);

        app(ClientOwnershipService::class)->assign($client, $advisor->id, 999);

        $this->assertSame($advisor->id, (int) $client->fresh()->owner_id);
        $this->assertSame('hs-owner-1', $client->fresh()->hubspot_owner_id);
        $this->assertDatabaseHas('negocios', ['user_id' => $client->id, 'hubspot_owner_id' => 'hs-owner-1']);
        $this->assertDatabaseHas('user_change_audits', ['user_id' => $client->id]);
    }

    public function test_random_assignment_chooses_only_an_active_mapped_hubspot_owner(): void
    {
        [$client, $advisor] = $this->seedOwner();

        $assigned = app(ClientOwnershipService::class)->assignRandom($client, 999);

        $this->assertSame($advisor->id, (int) $client->fresh()->owner_id);
        $this->assertSame('hs-owner-1', (string) $assigned->hubspot_owner_id);
    }

    public function test_non_client_and_inactive_or_unmapped_users_cannot_be_selected(): void
    {
        [$client, $advisor] = $this->seedOwner();
        $advisor->syncRoles('Ventas');
        DB::table('hubspot_owners')->where('id', 'hs-owner-1')->update(['active' => false]);

        try {
            app(ClientOwnershipService::class)->assign($client, $advisor->id);
            $this->fail('Expected validation failure for an inactive HubSpot owner.');
        } catch (\Illuminate\Validation\ValidationException) {
            $this->assertNull($client->fresh()->owner_id);
        }

        $internal = User::factory()->create()->syncRoles('Ventas');
        try {
            app(ClientOwnershipService::class)->assign($internal, $advisor->id);
            $this->fail('Expected validation failure for a non-client account.');
        } catch (\Illuminate\Validation\ValidationException) {
            $this->assertNull($internal->fresh()->owner_id);
        }
    }

    private function seedOwner(): array
    {
        $client = User::factory()->create()->syncRoles('Cliente');
        $advisor = User::factory()->create(['name' => 'Asesor elegible'])->syncRoles('Ventas');
        DB::table('hubspot_owners')->insert(['id' => 'hs-owner-1', 'name' => 'HubSpot Owner', 'email' => $advisor->email, 'active' => true]);
        DB::table('hubspot_owner_user')->insert(['user_id' => $advisor->id, 'hubspot_owner_id' => 'hs-owner-1']);

        return [$client, $advisor];
    }

    public function test_http_assignment_requires_an_internal_actor_and_visible_client(): void
    {
        [$client, $advisor] = $this->seedOwner();
        $url = route('client-ownership.assign', $client);
        $this->patchJson($url, ['owner_user_id' => $advisor->id])->assertUnauthorized();
        $client->givePermissionTo('crud.users.index');
        $this->actingAs($client)->patchJson($url, ['owner_user_id' => $advisor->id])->assertForbidden();
        $client->assignRole('Administrador');
        $this->postJson(route('client-ownership.random', $client))->assertForbidden();
        $client->syncRoles('Cliente');
        $advisor->givePermissionTo('crud.users.index');
        $this->actingAs($advisor)->patchJson($url, ['owner_user_id' => $advisor->id])->assertForbidden();
        $client->forceFill(['owner_id' => $advisor->id])->save();
        $this->patchJson($url, ['owner_user_id' => $advisor->id])->assertRedirect();
        $admin = User::factory()->create()->syncRoles('Administrador'); $admin->givePermissionTo('crud.users.index');
        $this->actingAs($admin)->postJson(route('client-ownership.random', $client))->assertRedirect();
        $this->assertSame($advisor->id, (int) $client->fresh()->owner_id);
    }

    public function test_a_mapped_client_is_never_a_manual_or_random_owner(): void
    {
        [$client, $advisor] = $this->seedOwner(); $advisor->assignRole('Cliente');
        $this->assertCount(0, app(ClientOwnershipService::class)->eligibleOwners());
        $admin = User::factory()->create()->syncRoles('Administrador'); $admin->givePermissionTo('crud.users.index');
        $this->actingAs($admin)->patchJson(route('client-ownership.assign', $client), ['owner_user_id' => $advisor->id])->assertUnprocessable();
        $this->postJson(route('client-ownership.random', $client))->assertUnprocessable();
        $this->assertNull($client->fresh()->owner_id);
    }

    public function test_client_overview_combines_identity_with_search_and_random_assignment(): void
    {
        [$client, $advisor] = $this->seedOwner();
        $admin = User::factory()->create()->syncRoles('Administrador'); $admin->givePermissionTo('crud.users.index');
        $this->actingAs($admin);
        $client->forceFill(['owner_id' => $advisor->id])->save();
        $html = view('crud.users.partials.client-overview', ['user' => $client, 'cosViewRoleId' => 1, 'ownerOptions' => app(ClientOwnershipService::class)->eligibleOwners()])->render();
        $this->assertStringContainsString(e($client->name), $html);
        $this->assertStringContainsString(e($client->email), $html);
        $this->assertStringContainsString('Usuario asignado', $html);
        $this->assertStringContainsString('id="client-ownership"', $html);
        $this->assertStringContainsString('Seleccionar propietario', $html);
        $this->assertStringContainsString('Asignar aleatoriamente', $html);
        $this->assertStringContainsString('Asesor elegible', $html);
        if ($directory = getenv('SEFAR_OWNERSHIP_PREVIEW_DIR')) file_put_contents($directory.'/ownership.html', $html);
    }
}
