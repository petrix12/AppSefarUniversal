<?php

namespace Tests\Feature;

use App\Http\Middleware\AuditRequests;
use App\Models\{Compras, Servicio, User};
use App\Services\{HubspotService, MondayRegistrationService};
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\{DB, Http, Mail, Schema};
use PHPUnit\Framework\Attributes\DataProvider;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class InternalAccountRoleProtectionTest extends TestCase
{
    use \Tests\Concerns\RegistrationSchema;

    protected function setUp(): void
    {
        parent::setUp();
        config(['registration_security.email_verification_required' => false]); // Ensure role checks, rather than a missing confirmation, reject these submissions.
        config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:',
            'cache.default' => 'array', 'session.driver' => 'array', 'app.key' => 'base64:'.base64_encode(str_repeat('r', 32))]);
        DB::purge('sqlite');
        Mail::fake();
        Http::preventStrayRequests();
        $this->withoutMiddleware(AuditRequests::class);
        $this->createRegistrationSchema();
        Schema::table('users', fn (Blueprint $table) => $table->boolean('is_superadmin')->default(false));
        Role::findOrCreate('Administrador');
        Role::findOrCreate('Ventas');
        $this->mock(HubspotService::class)->shouldNotReceive('searchContactByEmail');
        $this->mock(MondayRegistrationService::class)->shouldNotReceive('syncAfterPayment');
        Servicio::create(['nombre' => 'Servicio de prueba', 'id_hubspot' => 'registration-test', 'precio' => 299]);
    }

    #[DataProvider('internalAccounts')]
    public function test_public_registration_cannot_change_staff_roles_or_registration_data(array $roles, bool $superadmin, string $matchingField): void
    {
        $user = User::factory()->create(['email' => 'staff@correo.invalid', 'passport' => 'STAFF-13515', 'servicio' => 'original', 'pay' => 2]);
        $user->syncRoles($roles);
        $user->forceFill(['is_superadmin' => $superadmin])->save();
        $beforeRoles = $user->getRoleNames()->all();
        $beforePermissions = $user->getAllPermissions()->pluck('name')->all();
        $input = $this->input();
        $input[$matchingField] = $user->{$matchingField};

        $this->from('/registerv2')->post('/registerv2', $input)
            ->assertRedirect('/registerv2')->assertSessionHasErrors('email');

        $fresh = $user->fresh();
        $this->assertSame($beforeRoles, $fresh->getRoleNames()->all());
        $this->assertSame($beforePermissions, $fresh->getAllPermissions()->pluck('name')->all());
        $this->assertSame($superadmin, $fresh->is_superadmin);
        $this->assertSame('original', $fresh->servicio);
        $this->assertSame(2, (int) $fresh->pay);
        $this->assertSame('staff@correo.invalid', $fresh->email);
        $this->assertDatabaseCount('users', 1);
        $this->assertDatabaseCount('compras', 0);
        $this->assertDatabaseCount('agclientes', 0);
        $this->assertGuest();
        Mail::assertNothingSent();
        Http::assertNothingSent();
    }

    public static function internalAccounts(): array
    {
        $cases = [];
        foreach (['email', 'passport'] as $field) {
            $cases['superadmin '.$field] = [['Administrador'], true, $field];
            $cases['administrator '.$field] = [['Administrador'], false, $field];
            $cases['sales '.$field] = [['Ventas'], false, $field];
            $cases['mixed roles '.$field] = [['Administrador', 'Cliente'], false, $field];
            $cases['conflicting superadmin '.$field] = [['Cliente'], true, $field];
            $cases['unassigned '.$field] = [[], false, $field];
        }
        return $cases;
    }

    public function test_existing_represented_accounts_keep_the_registration_flow(): void
    {
        $user = User::factory()->create(['email' => 'represented@correo.invalid', 'passport' => 'REPRESENTED-123', 'pay' => 0]);
        $input = array_replace($this->input(), ['email' => $user->email, 'passport' => $user->passport]);

        $this->post('/registerv2', $input)->assertOk()->assertSessionHasNoErrors();

        $this->assertSame(['Cliente'], $user->fresh()->getRoleNames()->all());
        $this->assertFalse($user->fresh()->is_superadmin);
        $this->assertSame('registration-test', $user->fresh()->servicio);
        $this->assertSame($user->id, Compras::sole()->id_user);
        $this->assertDatabaseCount('users', 1);
        Http::assertNothingSent();
    }

    public function test_bulk_default_role_assignment_skips_superadmins_and_uses_the_role_name(): void
    {
        $super = User::factory()->create(['email' => 'super@correo.invalid']);
        $super->syncRoles([]);
        $super->forceFill(['is_superadmin' => true])->save();
        $legacy = User::factory()->create(['email' => 'legacy@correo.invalid']);
        $legacy->syncRoles([]);
        $staff = User::factory()->create(['email' => 'sales@correo.invalid'])->syncRoles(['Ventas']);
        $mixed = User::factory()->create(['email' => 'mixed@correo.invalid'])->syncRoles(['Administrador', 'Cliente']);
        $mixed->forceFill(['is_superadmin' => true])->save();
        $this->assertNotSame(5, Role::findByName('Cliente')->id);

        $this->artisan('users:assign-client-role')->assertSuccessful();
        $this->artisan('users:assign-client-role')->assertSuccessful();

        $this->assertSame([], $super->fresh()->getRoleNames()->all());
        $this->assertTrue($super->fresh()->isSuperadmin());
        $this->assertSame(['Cliente'], $legacy->fresh()->getRoleNames()->all());
        $this->assertSame(['Ventas'], $staff->fresh()->getRoleNames()->all());
        $this->assertEqualsCanonicalizing(['Administrador', 'Cliente'], $mixed->fresh()->getRoleNames()->all());
        $this->assertSame(1, $legacy->roles()->count());
        Mail::assertNothingSent();
        Http::assertNothingSent();
    }

    private function input(): array
    {
        return ['nombres' => 'Persona', 'apellidos' => 'De prueba', 'email' => 'new@correo.invalid',
            'passport' => 'NEW-12345', 'phone' => '000000000', 'pais_de_nacimiento' => 'Pais de prueba',
            'servicio' => 'registration-test', 'rol' => 'cliente', 'pay' => '0', 'antepasados' => '0'];
    }
}
