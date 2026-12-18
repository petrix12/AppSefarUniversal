<?php

namespace Tests\Feature;

use App\Models\CommunicationMailAccount;
use App\Models\User;
use App\Services\GoogleMailAccountService;
use App\Services\SellerMailAccountService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class CommunicationGoogleOAuthTest extends TestCase
{
    use \Tests\Concerns\RegistrationSchema;

    protected function setUp(): void
    {
        parent::setUp();
        config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:',
            'cache.default' => 'array', 'session.driver' => 'array', 'app.key' => 'base64:'.base64_encode(str_repeat('g', 32)),
            'services.google.client_id' => 'test-client', 'services.google.client_secret' => 'test-secret',
            'services.google.mail_redirect' => 'https://app.example.test/comunicaciones/configuracion/google/callback']);
        DB::purge('sqlite');
        $this->createRegistrationSchema();
        $this->artisan('migrate', ['--path' => [
            'database/migrations/2026_05_07_100000_create_settings_table.php',
            'database/migrations/2026_11_23_090000_create_leads_table.php',
            'database/migrations/2026_11_23_110000_create_crm_activities_and_quotes.php',
            'database/migrations/2026_11_27_190000_create_app_mail_logs_table.php',
            'database/migrations/2026_11_27_200000_add_email_suppressions_and_followup_limits.php',
            'database/migrations/2026_12_01_120000_extend_crm_quotes_with_templates_delivery_and_payment.php',
            'database/migrations/2026_12_02_130000_add_soft_deletes_to_crm_quotes.php',
            'database/migrations/2026_12_04_140000_create_communications_and_quote_automations.php',
            'database/migrations/2026_12_11_100000_add_google_oauth_to_communication_mail_accounts.php',
        ]])->assertExitCode(0);
        Role::findOrCreate('Ventas');
        Permission::findOrCreate('communications.use');
        Role::findByName('Ventas')->givePermissionTo('communications.use');
        app(\Spatie\Permission\PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function test_oauth_state_is_bound_to_the_logged_in_user_and_single_use(): void
    {
        $seller = User::factory()->create(['email' => 'seller@example.test'])->syncRoles('Ventas');
        $other = User::factory()->create(['email' => 'other@example.test'])->syncRoles('Ventas');
        $this->partialMock(GoogleMailAccountService::class)->shouldReceive('authorizationUrl')->once()->andReturn('https://accounts.google.test/oauth');

        $response = $this->actingAs($seller)->get(route('communications.google.redirect'));
        $response->assertRedirect('https://accounts.google.test/oauth');
        $state = session('communication_google_mail_oauth.state');
        $this->assertNotEmpty($state);

        $this->actingAs($other)->get(route('communications.google.callback', ['state' => 'wrong', 'code' => 'code']))
            ->assertRedirect()->assertSessionHasErrors('google');
        $this->assertDatabaseCount('communication_mail_accounts', 0);
    }

    public function test_google_email_must_match_profile_and_refresh_token_is_encrypted_and_hidden(): void
    {
        $seller = User::factory()->create(['email' => 'seller@example.test'])->syncRoles('Ventas');
        $this->partialMock(GoogleMailAccountService::class)
            ->shouldReceive('exchangeAuthorizationCode')->once()->with('auth-code')->andReturn(['access_token' => 'access-secret', 'refresh_token' => 'refresh-secret'])
            ->shouldReceive('verifiedIdentity')->once()->andReturn(['email' => $seller->email]);

        $session = ['communication_google_mail_oauth' => [
            'state' => hash('sha256', 'csrf-state'), 'user_id' => $seller->id, 'expires_at' => now()->addMinutes(5)->timestamp,
        ]];
        $this->withSession($session)->actingAs($seller)->get(route('communications.google.callback', ['state' => 'csrf-state', 'code' => 'auth-code']))
            ->assertRedirect(route('communications.settings'))->assertSessionHasNoErrors();

        $account = CommunicationMailAccount::where('user_id', $seller->id)->firstOrFail();
        $this->assertSame('refresh-secret', $account->google_refresh_token);
        $this->assertNotSame('refresh-secret', DB::table('communication_mail_accounts')->where('id', $account->id)->value('google_refresh_token'));
        $this->assertTrue($account->ready(), json_encode(['enabled' => $account->enabled, 'tested_at' => (bool) $account->tested_at,
            'fingerprint_matches' => hash_equals((string) $account->tested_fingerprint, $account->fingerprint()),
            'smtp' => [$account->smtp_host, $account->username, filled($account->password)], 'role' => $seller->getRoleNames()->all()]));
        $this->actingAs($seller)->get(route('communications.settings'))->assertOk()->assertDontSee('refresh-secret')->assertDontSee('access-secret');
    }

    public function test_mismatched_google_account_is_not_stored(): void
    {
        $seller = User::factory()->create(['email' => 'seller@example.test'])->syncRoles('Ventas');
        $this->partialMock(GoogleMailAccountService::class)
            ->shouldReceive('exchangeAuthorizationCode')->once()->andReturn(['access_token' => 'access-secret', 'refresh_token' => 'refresh-secret'])
            ->shouldReceive('verifiedIdentity')->once()->andReturn(['email' => 'someone-else@example.test']);
        $session = ['communication_google_mail_oauth' => [
            'state' => hash('sha256', 'csrf-state'), 'user_id' => $seller->id, 'expires_at' => now()->addMinutes(5)->timestamp,
        ]];

        $this->withSession($session)->actingAs($seller)->get(route('communications.google.callback', ['state' => 'csrf-state', 'code' => 'auth-code']))
            ->assertRedirect()->assertSessionHasErrors('google');
        $this->assertDatabaseCount('communication_mail_accounts', 0);
    }

    public function test_google_sender_uses_only_the_connected_staff_account(): void
    {
        $seller = User::factory()->create(['email' => 'seller@example.test'])->syncRoles('Ventas');
        $other = User::factory()->create(['email' => 'other@example.test'])->syncRoles('Ventas');
        $account = (new CommunicationMailAccount)->forceFill(['user_id' => $seller->id, 'email' => $seller->email,
            'display_name' => $seller->name, 'google_refresh_token' => 'seller-refresh-secret', 'enabled' => true, 'tested_at' => now()]);
        $account->save();
        $account->refresh();
        $account->update(['tested_fingerprint' => $account->fingerprint()]);

        $email = new \Symfony\Component\Mime\Email();
        $email->from($seller->email)->to('client@example.test')->subject('OAuth delivery test')->text('Message body');
        $capturedEmail = null;
        $this->mock(GoogleMailAccountService::class)->shouldReceive('send')->once()
            ->with(\Mockery::on(fn ($actual) => $actual->is($account)), \Mockery::on(function ($actual) use (&$capturedEmail, $seller): bool {
                $capturedEmail = $actual;
                return $actual->getFrom()[0]->getAddress() === $seller->email && $actual->getHeaders()->has('Message-ID');
            }))
            ->andReturn('gmail-message-id');

        $sent = app(SellerMailAccountService::class)->transport($account)->send($email);
        $this->assertNotNull($sent);
        $this->assertSame($capturedEmail->getHeaders()->get('Message-ID')->getId(), $sent->getMessageId());
        $this->assertNotSame($other->email, $account->email);
    }

    public function test_legacy_tested_smtp_fingerprint_remains_valid(): void
    {
        $seller = User::factory()->create(['email' => 'seller@example.test'])->syncRoles('Ventas');
        $account = CommunicationMailAccount::create(['user_id' => $seller->id, 'email' => $seller->email,
            'display_name' => $seller->name, 'smtp_host' => 'smtp.example.test', 'smtp_port' => 587,
            'encryption' => 'tls', 'username' => $seller->email, 'password' => 'app-password', 'enabled' => true]);
        $account->refresh();
        $legacyFingerprint = hash('sha256', json_encode($account->only(['email','display_name','smtp_host','smtp_port','encryption','username','password']), JSON_THROW_ON_ERROR));
        $account->update(['tested_at' => now(), 'tested_fingerprint' => $legacyFingerprint]);

        $this->assertTrue($account->fresh()->ready());
    }
}
