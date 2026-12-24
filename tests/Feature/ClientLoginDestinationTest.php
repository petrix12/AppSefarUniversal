<?php

namespace Tests\Feature;

use App\Http\Middleware\AuditRequests;
use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\{DB, Http, Mail, Queue, Schema};
use Laravel\Fortify\Contracts\TwoFactorLoginResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class ClientLoginDestinationTest extends TestCase
{
    use \Tests\Concerns\RegistrationSchema;

    protected function setUp(): void
    {
        parent::setUp();
        config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:',
            'cache.default' => 'array', 'session.driver' => 'array']);
        DB::purge('sqlite');
        Http::preventStrayRequests(); Mail::fake(); Queue::fake();
        $this->withoutMiddleware(AuditRequests::class);
        $this->createRegistrationSchema();
        Role::findOrCreate('Administrador');
        $this->artisan('migrate', ['--path' => 'database/migrations/2014_10_12_200000_add_two_factor_columns_to_users_table.php'])->assertSuccessful();
        Schema::table('users', fn (Blueprint $table) => $table->timestamp('two_factor_confirmed_at')->nullable());
    }

    #[DataProvider('clientStates')]
    public function test_clients_land_on_their_cos_regardless_of_legacy_onboarding_flags(int $pay, bool $signed): void
    {
        $user = User::factory()->create(['pay' => $pay, 'contrato' => $signed, 'servicio' => 'Española Sefardi'])->syncRoles('Cliente');
        $this->withSession(['url.intended' => route('clientes.pay')])->post('/login', [
            'email' => $user->email, 'password' => 'password',
        ])->assertRedirect(route('clientes.status'))->assertSessionMissing('url.intended');
        $this->assertAuthenticatedAs($user);
        $this->get('/')->assertRedirect(route('clientes.status'));
        $this->assertSame($pay, (int) $user->fresh()->pay);
        $this->assertSame($signed, (bool) $user->fresh()->contrato);
        $this->assertDatabaseCount('compras', 0);
        Http::assertNothingSent(); Mail::assertNothingSent();
    }

    public static function clientStates(): array
    {
        return [[0, false], [1, false], [2, false], [2, true], [3, true], [99, false]];
    }

    public function test_client_role_takes_precedence_over_an_internal_intended_url(): void
    {
        $user = User::factory()->create()->syncRoles(['Administrador', 'Cliente']);
        $this->withSession(['url.intended' => url('/users')])->post('/login', [
            'email' => $user->email, 'password' => 'password',
        ])->assertRedirect(route('clientes.status'));
    }

    public function test_internal_users_keep_their_intended_destination(): void
    {
        $user = User::factory()->create()->syncRoles('Administrador');
        $this->withSession(['url.intended' => url('/users')])->post('/login', [
            'email' => $user->email, 'password' => 'password',
        ])->assertRedirect(url('/users'));
    }

    public function test_invalid_credentials_cannot_reach_the_client_cos(): void
    {
        $user = User::factory()->create()->syncRoles('Cliente');
        $this->post('/login', ['email' => $user->email, 'password' => 'wrong-password'])->assertSessionHasErrors('email');
        $this->assertGuest();
    }

    public function test_two_factor_challenge_is_required_before_redirecting_to_the_cos(): void
    {
        $user = User::factory()->create([
            'two_factor_secret' => encrypt('ABCDEFGHIJKLMNOP'),
            'two_factor_recovery_codes' => encrypt(json_encode(['recovery-code-fixture'])),
            'two_factor_confirmed_at' => now(),
        ])->syncRoles('Cliente');
        $this->withSession(['url.intended' => route('clientes.pay')])->post('/login', [
            'email' => $user->email, 'password' => 'password',
        ])->assertRedirect(route('two-factor.login'));
        $this->assertGuest();
        $this->post('/two-factor-challenge', ['recovery_code' => 'invalid'])->assertSessionHasErrors();
        $this->assertGuest();
        $this->post('/two-factor-challenge', ['recovery_code' => 'recovery-code-fixture'])
            ->assertRedirect(route('clientes.status'))->assertSessionMissing('url.intended');
        $this->assertAuthenticatedAs($user);
    }

    public function test_json_login_responses_preserve_the_fortify_contract(): void
    {
        $user = User::factory()->create()->syncRoles('Cliente');
        $this->postJson('/login', ['email' => $user->email, 'password' => 'password'])
            ->assertOk()->assertExactJson(['two_factor' => false]);
        $request = request();
        $request->headers->set('Accept', 'application/json');
        $this->assertSame(204, app(TwoFactorLoginResponse::class)->toResponse($request)->getStatusCode());
    }
}
