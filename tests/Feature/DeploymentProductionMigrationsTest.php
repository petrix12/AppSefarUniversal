<?php

namespace Tests\Feature;

use App\Http\Controllers\DeployController;
use Illuminate\Support\Facades\Artisan;
use Tests\TestCase;

class DeploymentProductionMigrationsTest extends TestCase
{
    public function test_authorized_deploy_runs_migrations_without_an_interactive_production_prompt(): void
    {
        $this->app['env'] = 'production';
        Artisan::shouldReceive('call')->once()->with('migrate', ['--force' => true])->andReturn(0);
        Artisan::shouldReceive('output')->once()->andReturn('Migration completed');

        $method = new \ReflectionMethod(DeployController::class, 'runArtisanCommand');
        $result = $method->invoke(app(DeployController::class), 'migrate');

        $this->assertSame([0, 'Migration completed'], $result);
    }

    public function test_cache_cleanup_keeps_its_original_options(): void
    {
        Artisan::shouldReceive('call')->once()->with('optimize:clear', [])->andReturn(0);
        Artisan::shouldReceive('output')->once()->andReturn('Caches cleared');

        $method = new \ReflectionMethod(DeployController::class, 'runArtisanCommand');

        $this->assertSame([0, 'Caches cleared'], $method->invoke(app(DeployController::class), 'optimize:clear'));
    }
}
