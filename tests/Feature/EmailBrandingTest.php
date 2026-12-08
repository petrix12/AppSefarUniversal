<?php

namespace Tests\Feature;

use App\Models\Setting;
use App\Models\User;
use App\Services\AppEmailBranding;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class EmailBrandingTest extends TestCase
{
    use \Tests\Concerns\RegistrationSchema;

    private string $originalConnection;

    protected function setUp(): void
    {
        parent::setUp();
        $this->originalConnection = config('database.default');
        config(['database.connections.email_branding_test' => [
            'driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '', 'foreign_key_constraints' => true,
        ]]);
        DB::purge('email_branding_test');
        config(['database.default' => 'email_branding_test']);
        Http::preventStrayRequests();
        Mail::fake();
        $this->createRegistrationSchema();
        $this->artisan('migrate', ['--path' => 'database/migrations/2026_05_07_100000_create_settings_table.php'])->assertExitCode(0);
    }

    protected function tearDown(): void
    {
        DB::disconnect('email_branding_test');
        DB::purge('email_branding_test');
        config(['database.default' => $this->originalConnection]);
        parent::tearDown();
    }

    private function admin(): User
    {
        \Spatie\Permission\Models\Role::findOrCreate('Administrador');
        \Spatie\Permission\Models\Permission::findOrCreate('administrador');

        return tap(User::factory()->create(), function (User $user): void {
            $user->syncRoles(['Administrador']);
            $user->givePermissionTo('administrador');
        });
    }

    private function payload(array $overrides = []): array
    {
        return array_merge(app(AppEmailBranding::class)->defaults(), [
            'primary' => '#123456', 'accent' => '#b07840', 'page' => '#f0f2f5',
            'brand_name' => 'Sefar Universal', 'support_name' => 'Atención al Representado',
            'support_email' => 'ayuda@example.test', 'support_phone' => '+34 900 123 456',
            'footer_text' => 'Derecho Genealogista', 'logo_width' => 180,
            'logo_url' => 'https://cdn.example.test/logo.png',
        ], $overrides);
    }

    public function test_only_administrators_who_are_not_clients_can_manage_branding(): void
    {
        $this->get(route('admin.email-branding.edit'))->assertRedirect();
        $client = User::factory()->create();
        \Spatie\Permission\Models\Role::findOrCreate('Cliente');
        $client->assignRole('Cliente');

        $this->actingAs($client)->get(route('admin.email-branding.edit'))->assertForbidden();
        $this->actingAs($client)->put(route('admin.email-branding.update'), $this->payload())->assertForbidden();
        $mixed = $this->admin();
        $mixed->assignRole('Cliente');
        $this->actingAs($mixed)->get(route('admin.email-branding.edit'))->assertForbidden();
        $this->actingAs($this->admin())->get(route('admin.email-branding.edit'))->assertOk()
            ->assertSee('Identidad de los correos')->assertSee("previewData.delete('_method')", false)
            ->assertSee('Object.values(payload.errors || {}).flat()[0]', false);
    }

    public function test_preview_uses_validated_branding_without_persisting_or_sending(): void
    {
        $response = $this->actingAs($this->admin())->postJson(route('admin.email-branding.preview'), $this->payload([
            'brand_name' => '<strong>Vista de marca</strong>',
        ]))->assertOk();
        $html = $response->json('html');

        $this->assertStringContainsString('#123456', $html);
        $this->assertStringContainsString('Vista de marca', $html);
        $this->assertStringNotContainsString('<strong>Vista de marca</strong>', $html);
        $this->assertStringContainsString('href="https://app.sefaruniversal.com"', $html);
        $this->assertStringContainsString('sefar-email-content', $html);
        $this->assertSame(0, Setting::count());
        Mail::assertNothingSent();
    }

    public function test_saving_branding_updates_the_shared_theme_and_keeps_safe_contact_content(): void
    {
        $this->actingAs($this->admin())->put(route('admin.email-branding.update'), $this->payload([
            'support_name' => '<b>Equipo de apoyo</b>',
        ]))->assertRedirect(route('admin.email-branding.edit'));

        $saved = app(AppEmailBranding::class)->get();
        $html = view('mail.layouts.base', [
            'slot' => new \Illuminate\Support\HtmlString('<h1>Contenido intacto</h1><a class="sefar-email-action" href="https://app.sefaruniversal.com/secure">Continuar</a>'),
        ])->render();

        $this->assertSame('#123456', $saved['primary']);
        $this->assertSame('#b07840', $saved['accent']);
        $this->assertSame('Equipo de apoyo', $saved['support_name']);
        $this->assertStringContainsString('Contenido intacto', $html);
        $this->assertStringContainsString('https://app.sefaruniversal.com/secure', $html);
        $this->assertStringContainsString('tel:+34900123456', $html);
        $this->assertStringNotContainsString('<b>Equipo de apoyo</b>', $html);
        $colors = app(\App\Services\AppEmailTheme::class)->colors();
        $this->assertSame('#123456', $colors['primary']);
        $this->assertSame('#b07840', $colors['accent-light']);
        $this->assertStringContainsString('#123456', app(\App\Services\AppEmailTheme::class)->css());
        Mail::assertNothingSent();
    }

    public function test_invalid_colors_and_unsafe_or_signed_logo_urls_are_rejected(): void
    {
        $admin = $this->admin();
        foreach ([
            ['primary' => 'url(javascript:alert(1))'],
            ['logo_url' => 'javascript:alert(1)'],
            ['logo_url' => 'data:image/svg+xml,<svg>'],
            ['logo_url' => 'http://cdn.example.test/logo.png'],
            ['logo_url' => 'https://cdn.example.test/logo.png?token=secret'],
            ['logo_url' => 'https://user:pass@cdn.example.test/logo.png'],
        ] as $invalid) {
            $this->actingAs($admin)->postJson(route('admin.email-branding.preview'), $this->payload($invalid))->assertUnprocessable();
        }
        $this->assertSame(0, Setting::count());
        Mail::assertNothingSent();
    }

    public function test_missing_settings_table_returns_backward_compatible_defaults(): void
    {
        Schema::drop('settings');

        $this->assertSame('#093143', app(AppEmailBranding::class)->get()['primary']);
        $this->assertSame('+34 911 980 993', app(AppEmailBranding::class)->get()['support_phone']);
        $theme = app(\App\Services\AppEmailTheme::class);
        $colors = $theme->colors();
        $cssDefaults = $theme->colors([]);
        $this->assertSame($cssDefaults['primary'], $colors['primary']);
        $this->assertSame($cssDefaults['accent'], $colors['accent']);
        $this->assertSame($cssDefaults['page'], $colors['page']);
        $this->assertSame('#dbba72', $colors['accent-light']);
        $this->actingAs($this->admin())->from(route('admin.email-branding.edit'))
            ->put(route('admin.email-branding.update'), $this->payload())->assertSessionHasErrors('branding');
    }
}
