<?php

namespace Tests\Feature;

use App\Models\Setting;
use App\Models\User;
use App\Services\CosBanner;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class CosBannerTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->artisan('migrate', ['--path' => [
            'database/migrations/2014_10_12_000000_create_users_table.php',
            'database/migrations/2021_03_08_173429_create_permission_tables.php',
            'database/migrations/2026_05_07_100000_create_settings_table.php',
        ]])->assertExitCode(0);
        if (! Schema::hasColumn('users', 'is_superadmin')) {
            Schema::table('users', fn ($table) => $table->boolean('is_superadmin')->default(false));
        }
        foreach (['Administrador', 'Cliente', 'Ventas'] as $role) Role::findOrCreate($role, 'web');
        Route::middleware('web')->group(fn () => require base_path('routes/cos-banner.php'));
        Storage::fake('public');
        Http::preventStrayRequests();
        Mail::fake();
        Queue::fake();
    }

    private function actor(array $roles = [], bool $superadmin = false): User
    {
        $user = User::factory()->create(['email_verified_at' => now()]);
        if ($roles) $user->syncRoles($roles);
        if ($superadmin) {
            $user->syncRoles([]);
            $user->forceFill(['is_superadmin' => true])->save();
            $user->refresh();
        }
        return $user;
    }

    public function test_only_verified_internal_admins_and_superadmins_can_manage_the_banner(): void
    {
        $this->get('/admin/cos-banner')->assertRedirect(route('login'));
        $this->actingAs($this->actor(['Cliente']))->get('/admin/cos-banner')->assertForbidden();
        $this->actingAs($this->actor(['Ventas']))->get('/admin/cos-banner')->assertForbidden();
        $this->actingAs($this->actor(['Administrador', 'Cliente']))->get('/admin/cos-banner')->assertForbidden();
        $this->actingAs($this->actor(['Administrador']))->get('/admin/cos-banner')->assertOk();
        $superadmin = $this->actor([], true);
        $this->assertSame(1, (int) $superadmin->getAttribute('is_superadmin'));
        $this->assertFalse($superadmin->hasRole('Cliente'));
        $this->actingAs($superadmin)->get('/admin/cos-banner')->assertOk();

        $unverified = User::factory()->create(['email_verified_at' => null])->syncRoles(['Administrador']);
        $this->actingAs($unverified)->get('/admin/cos-banner')->assertForbidden();
    }

    public function test_valid_image_is_saved_with_uuid_and_invalid_files_or_urls_are_rejected(): void
    {
        $admin = $this->actor(['Administrador']);
        $this->actingAs($admin)->put('/admin/cos-banner', [
            'image' => UploadedFile::fake()->image('banner.jpg', 1600, 400),
            'url' => 'https://example.test/cos', 'alt' => 'Aviso del proceso', 'enabled' => '1',
        ])->assertSessionHasNoErrors()->assertRedirect('/admin/cos-banner');

        $path = Setting::get('cos.banner.image');
        $this->assertMatchesRegularExpression('~^cos-banners/[0-9a-f-]{36}\.jpg$~', $path);
        Storage::disk('public')->assertExists($path);
        $this->assertSame('1', Setting::get('cos.banner.enabled'));

        $previous = $path;
        $this->put('/admin/cos-banner', [
            'image' => UploadedFile::fake()->image('bad.svg'), 'url' => 'javascript:alert(1)',
            'alt' => str_repeat('a', 161), 'enabled' => '1',
        ])->assertSessionHasErrors(['image', 'url', 'alt']);
        $this->assertSame($previous, Setting::get('cos.banner.image'));

        $this->put('/admin/cos-banner', [
            'image' => UploadedFile::fake()->image('large.jpg')->size(4097),
        ])->assertSessionHasErrors('image');
        $this->assertSame($previous, Setting::get('cos.banner.image'));

        $this->put('/admin/cos-banner', [
            'url' => 'https://example.test/new', 'alt' => '', 'enabled' => '1',
        ])->assertSessionHasNoErrors()->assertRedirect('/admin/cos-banner');
        $this->assertSame($previous, Setting::get('cos.banner.image'));
        $this->assertSame('Información destacada de Sefar Universal', Setting::get('cos.banner.alt'));
    }

    public function test_admin_gets_service_unavailable_when_settings_table_is_missing(): void
    {
        Schema::drop('settings');
        $this->actingAs($this->actor(['Administrador']))->get('/admin/cos-banner')->assertServiceUnavailable();
    }

    public function test_banner_is_hidden_without_enabled_image_and_rejects_unsafe_stored_link(): void
    {
        $this->assertSame(['image' => null, 'url' => null, 'alt' => '', 'enabled' => false], app(CosBanner::class)->configuration());
        $this->assertStringNotContainsString('<img', view('crud.users.partials.cos-banner')->render());

        Storage::disk('public')->put('cos-banners/current.webp', 'image-bytes');
        Setting::set('cos.banner.image', 'cos-banners/current.webp');
        Setting::set('cos.banner.url', 'javascript:alert(1)');
        Setting::set('cos.banner.alt', 'Promoción');
        Setting::set('cos.banner.enabled', '1');
        $html = view('crud.users.partials.cos-banner')->render();
        $this->assertStringContainsString('alt="Promoción"', $html);
        $this->assertStringNotContainsString('javascript:', $html);
        $this->assertStringNotContainsString('<a ', $html);
        $this->assertStringContainsString('aspect-ratio:4/1', $html);

        Setting::set('cos.banner.enabled', '0');
        $this->assertStringNotContainsString('<img', view('crud.users.partials.cos-banner')->render());
    }
}
