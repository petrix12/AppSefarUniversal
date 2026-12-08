<?php

namespace Tests\Feature;

use App\Http\Middleware\AuditRequests;
use App\Models\OrganizationPosition;
use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class OrganizationTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:', 'cache.default' => 'array']);
        DB::purge('sqlite');
        Http::preventStrayRequests();
        Mail::fake();
        $this->withoutMiddleware(AuditRequests::class);
        Schema::create('users', function (Blueprint $table): void {
            $table->id();
            $table->string('name');
            $table->string('email')->unique();
            $table->string('password')->nullable();
            $table->string('phone')->nullable();
            $table->string('remember_token')->nullable();
            $table->string('hubspot_owner_id')->nullable();
            $table->boolean('is_superadmin')->default(false);
            $table->timestamp('email_verified_at')->nullable();
            $table->timestamps();
        });
        require_once database_path('migrations/2021_03_08_173429_create_permission_tables.php');
        (new \CreatePermissionTables())->up();
        Permission::findOrCreate('administrador');
        Role::findOrCreate('Administrador')->givePermissionTo('administrador');
        Role::findOrCreate('Empleado');
        Role::findOrCreate('Cliente');
        (require database_path('migrations/2026_12_07_100000_create_organization_positions_table.php'))->up();
        (require database_path('migrations/2026_12_07_110000_add_vacancies_to_organization_positions.php'))->up();
    }

    private function user(string $role = 'Administrador', bool $superadmin = false): User
    {
        $id = DB::table('users')->insertGetId([
            'name' => 'Cuenta '.$role, 'email' => uniqid('employee-', true).'@example.test', 'is_superadmin' => $superadmin,
        ]);
        $user = User::findOrFail($id);
        $user->syncRoles([$role]);

        return $user;
    }

    private function position(string $key = 'contraloria'): OrganizationPosition
    {
        return OrganizationPosition::where('key', $key)->firstOrFail();
    }

    private function payload(OrganizationPosition $position, array $extra = []): array
    {
        return array_merge($position->only(['title', 'employee_name', 'department', 'user_id']), $extra);
    }

    public function test_initial_roster_preserves_hierarchy_and_shared_reporting(): void
    {
        $this->assertSame(38, OrganizationPosition::count());
        $president = $this->position('presidencia');
        $this->assertSame(8, OrganizationPosition::where('reports_to_id', $president->id)->count());
        $this->assertEquals($president->id, $this->position()->reports_to_id);
        $this->assertEquals($this->position('operaciones')->id, $this->position('operativo')->reports_to_id);
        $this->assertEquals($this->position('talento')->id, $this->position('mensajeria')->reports_to_id);
        foreach (['atc', 'ventas'] as $key) {
            $this->assertEquals($this->position('administracion')->id, $this->position($key)->reports_to_id);
            $this->assertEquals($this->position('comunicaciones')->id, $this->position($key)->secondary_reports_to_id);
        }
        $this->assertSame(0, OrganizationPosition::whereNotNull('user_id')->count());
    }

    public function test_admin_can_render_chart_and_pending_employee_profile(): void
    {
        $this->actingAs($this->user());
        $this->get(route('organization.index'))->assertOk()->assertSee('37 pendientes de vincular')->assertSee('1 cargo vacante')->assertSee('Contralor General')->assertDontSee('Gabriela Romero');
        $this->get(route('organization.show', $this->position()))->assertOk()->assertSee('Esta persona necesita una cuenta interna');
    }

    public function test_guests_staff_and_mixed_client_admin_cannot_access_indicators_or_edit(): void
    {
        $position = $this->position();
        $this->get(route('organization.index'))->assertRedirect();
        foreach ([$this->user('Empleado'), $this->user('Cliente')] as $user) {
            // Even granting administrator permission to a Cliente must not expose staff data.
            if ($user->hasRole('Cliente')) {
                $user->givePermissionTo('administrador');
            }
            $this->actingAs($user)->get(route('organization.index'))->assertForbidden();
            $this->get(route('organization.show', $position))->assertForbidden();
            $this->patch(route('organization.update', $position), $this->payload($position))->assertForbidden();
        }
    }

    public function test_linking_existing_account_requires_internal_unique_identity(): void
    {
        $this->actingAs($this->user());
        $position = $this->position();
        $client = $this->user('Cliente');
        $this->patch(route('organization.update', $position), $this->payload($position, ['user_id' => $client->id]))
            ->assertSessionHasErrors('user_id');
        $employee = $this->user('Empleado');
        $this->patch(route('organization.update', $position), $this->payload($position, ['user_id' => $employee->id]))->assertRedirect();
        $this->assertEquals($employee->id, $position->fresh()->user_id);
        $another = $this->position('sistemas');
        $this->patch(route('organization.update', $another), $this->payload($another, ['user_id' => $employee->id]))
            ->assertSessionHasErrors('user_id');
        $this->get(route('organization.show', $position))->assertOk()->assertSee('Fuentes externas')->assertSee('No disponible');
    }

    public function test_changing_employee_clears_previous_external_identities(): void
    {
        $this->actingAs($this->user());
        $position = $this->position();
        $position->update(['user_id' => $this->user('Empleado')->id, 'hubspot_employee_id' => '11', 'monday_employee_id' => '22']);
        $this->patch(route('organization.update', $position), $this->payload($position, [
            'user_id' => $this->user('Empleado')->id, 'hubspot_employee_id' => '11', 'monday_employee_id' => '22',
        ]))->assertRedirect();
        $this->assertNull($position->fresh()->hubspot_employee_id);
        $this->assertNull($position->fresh()->monday_employee_id);
    }

    public function test_external_identities_must_be_unique_and_well_formed(): void
    {
        $this->actingAs($this->user());
        $this->position('sistemas')->update(['monday_employee_id' => '22']);
        $position = $this->position();
        $this->patch(route('organization.update', $position), $this->payload($position, [
            'monday_employee_id' => '22', 'teamleader_employee_id' => 'client-contact', 'hubspot_employee_id' => '001',
        ]))->assertSessionHasErrors(['monday_employee_id', 'teamleader_employee_id', 'hubspot_employee_id']);
    }

    public function test_superadmin_can_create_and_link_internal_account_without_overwriting_a_link(): void
    {
        $this->actingAs($this->user('Administrador', true));
        $position = $this->position();
        $this->get(route('crm.internal-users.create', ['organization_position' => $position->id]))
            ->assertOk()->assertSee($position->title);
        Password::shouldReceive('broker')->once()->andReturnSelf();
        Password::shouldReceive('sendResetLink')->once()->with(['email' => 'contralor@example.test'])->andReturn(Password::RESET_LINK_SENT);
        $payload = ['name' => 'Nueva persona', 'email' => 'contralor@example.test', 'roles' => ['Empleado'], 'organization_position' => $position->id];
        $this->post(route('crm.internal-users.store'), $payload)->assertRedirect(route('organization.show', $position));
        $account = $position->fresh()->user;
        $this->assertTrue($account->hasRole('Empleado'));
        $this->assertFalse($account->hasRole('Cliente'));
        $payload['email'] = 'second@example.test';
        $this->post(route('crm.internal-users.store'), $payload)->assertSessionHasErrors('organization_position');
        $this->assertDatabaseMissing('users', ['email' => 'second@example.test']);
        Http::assertNothingSent();
        Mail::assertNothingOutgoing();
    }

    public function test_regular_admin_cannot_create_employee_accounts(): void
    {
        $this->actingAs($this->user());
        $this->post(route('crm.internal-users.store'), [])->assertForbidden();
    }

    public function test_vacancy_has_no_employee_indicators_and_can_be_filled_with_an_existing_account(): void
    {
        $this->actingAs($this->user());
        $position = $this->position('community-gabriela');
        $this->assertTrue($position->is_vacant);
        $this->assertSame('', $position->employee_name);
        $this->get(route('organization.show', $position))->assertOk()->assertSee('Este cargo está vacante')->assertDontSee('Ingresos a la app');
        $employee = $this->user('Empleado');
        $this->patch(route('organization.update', $position), $this->payload($position, [
            'is_vacant' => 0, 'employee_name' => 'Nueva persona', 'user_id' => $employee->id,
        ]))->assertRedirect();
        $this->assertFalse($position->fresh()->is_vacant);
        $this->assertEquals($employee->id, $position->fresh()->user_id);
    }

    public function test_marking_vacancy_unlinks_previous_account_and_sources_but_preserves_user(): void
    {
        $this->actingAs($this->user());
        $position = $this->position('sistemas');
        $employee = $this->user('Empleado');
        $position->update(['user_id' => $employee->id, 'hubspot_employee_id' => '88', 'monday_employee_id' => '99']);
        $this->patch(route('organization.update', $position), $this->payload($position, ['clear_occupant' => 1]))->assertRedirect();
        $this->assertTrue($position->fresh()->is_vacant);
        $this->assertSame('', $position->fresh()->employee_name);
        $this->assertNull($position->fresh()->user_id);
        $this->assertNull($position->fresh()->hubspot_employee_id);
        $this->assertNull($position->fresh()->monday_employee_id);
        $this->assertDatabaseHas('users', ['id' => $employee->id]);
    }

    public function test_vacancy_migration_removes_gabriela_from_existing_roster_without_deleting_account(): void
    {
        $migration = require database_path('migrations/2026_12_07_110000_add_vacancies_to_organization_positions.php');
        $migration->down();
        $employee = $this->user('Empleado');
        DB::table('organization_positions')->where('key', 'community-gabriela')->update(['employee_name' => 'Gabriela Romero', 'user_id' => $employee->id]);
        $migration->up();
        $position = $this->position('community-gabriela');
        $this->assertTrue($position->is_vacant);
        $this->assertNull($position->user_id);
        $this->assertDatabaseHas('users', ['id' => $employee->id]);
    }


    public function test_occupant_comes_from_profile_and_unlinked_positions_are_vacant(): void
    {
        $this->actingAs($this->user());
        $position = $this->position('community-gabriela');
        $this->get(route('organization.index'))->assertOk()->assertSee('organization-person-vacant', false);
        $this->get(route('organization.show', $position))->assertOk()->assertSee('name="employee_name"', false);
        $employee = $this->user('Empleado');
        $this->patch(route('organization.update', $position), [
            'title' => $position->title, 'department' => $position->department,
            'user_id' => $employee->id, 'employee_name' => 'Nombre que debe ignorarse',
        ])->assertRedirect();
        $this->assertSame($employee->name, $position->fresh()->employee_name);
        $employee->update(['name' => 'Nombre actualizado desde el perfil']);
        $this->get(route('organization.show', $position))->assertOk()->assertSee('Nombre actualizado desde el perfil')->assertDontSee('Nombre que debe ignorarse');
        $this->patch(route('organization.update', $position), [
            'title' => $position->title, 'department' => $position->department, 'user_id' => null, 'employee_name' => '',
        ])->assertRedirect();
        $this->assertTrue($position->fresh()->is_vacant);
        $this->assertDatabaseHas('users', ['id' => $employee->id]);
    }

    public function test_manual_name_identifies_person_without_account_and_blank_name_means_vacancy(): void
    {
        $this->actingAs($this->user());
        $position = $this->position('community-gabriela');
        $this->patch(route('organization.update', $position), $this->payload($position, [
            'user_id' => null, 'employee_name' => 'Persona sin cuenta',
        ]))->assertRedirect();
        $this->assertFalse($position->fresh()->is_vacant);
        $this->assertSame('Persona sin cuenta', $position->fresh()->occupant_name);
        $this->get(route('organization.show', $position))->assertOk()->assertSee('Persona sin cuenta')->assertSee('Esta persona necesita una cuenta interna');
    }

    public function test_period_is_validated_and_account_deletion_marks_position_pending(): void
    {
        $this->actingAs($this->user());
        $position = $this->position();
        $employee = $this->user('Empleado');
        $position->update(['user_id' => $employee->id]);
        $this->getJson(route('organization.show', [$position, 'days' => 365]))->assertUnprocessable();
        DB::table('users')->where('id', $employee->id)->delete();
        $this->assertNull($position->fresh()->user_id);
    }
    public function test_readiness_reports_missing_identity_and_source_schema_without_personal_data_or_mutations(): void
    {
        $position = $this->position('sistemas');
        $employee = $this->user('Empleado');
        $position->update(['user_id' => $employee->id, 'hubspot_employee_id' => '123456789']);
        $this->assertEquals($position->id, $employee->organizationPosition->id);
        $this->position('comunicaciones')->update(['monday_employee_id' => '998877']);
        $exit = \Illuminate\Support\Facades\Artisan::call('organization:readiness', ['--json' => true]);
        $output = \Illuminate\Support\Facades\Artisan::output();
        $report = json_decode($output, true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame(0, $exit);
        $this->assertSame(['positions' => 38, 'linked' => 1, 'provisional' => 36, 'vacant' => 1, 'invalid_accounts' => 0], $report['counts']);
        $rows = collect($report['positions'])->keyBy('position_id');
        $this->assertSame('configured', $rows[$position->id]['identities']['hubspot']);
        $this->assertSame('orphaned', $rows[$this->position('comunicaciones')->id]['identities']['monday']);
        $this->assertFalse($report['source_schema']['hubspot']['negocios']);
        $this->assertFalse($report['completion_tracking']);
        foreach ([$employee->name, $employee->email, '123456789', '998877', 'Crisanto Bello'] as $privateValue) {
            $this->assertStringNotContainsString($privateValue, $output);
        }
        $this->assertSame('123456789', $position->fresh()->hubspot_employee_id);
        $this->assertSame(38, OrganizationPosition::count());
        Http::assertNothingSent();
        Mail::assertNothingOutgoing();
    }

    public function test_readiness_fails_clearly_if_organization_schema_is_missing(): void
    {
        Schema::drop('organization_positions');
        $this->assertSame(1, \Illuminate\Support\Facades\Artisan::call('organization:readiness', ['--json' => true]));
        $report = json_decode(\Illuminate\Support\Facades\Artisan::output(), true, flags: JSON_THROW_ON_ERROR);
        $this->assertFalse($report['available']);
        $this->assertContains('organization_positions', $report['missing_tables']);
    }

}
