<?php

namespace Tests;

use Illuminate\Contracts\Console\Kernel;

trait CreatesApplication
{
    /**
     * Creates the application.
     *
     * @return \Illuminate\Foundation\Application
     */
    public function createApplication()
    {
        $app = require __DIR__.'/../bootstrap/app.php';

        $app->make(Kernel::class)->bootstrap();

        if (! $app->environment('testing')) {
            throw new \LogicException('The test suite requires APP_ENV=testing.');
        }

        // RefreshDatabase runs before a test's setUp configuration. Isolate both
        // connections here so migrations cannot reach the application databases.
        $sqlite = array_replace($app['config']->get('database.connections.sqlite', []), [
            'driver' => 'sqlite', 'url' => null, 'database' => ':memory:',
        ]);
        $app['config']->set('database.default', 'sqlite');
        $app['config']->set('database.connections.sqlite', $sqlite);
        $app['config']->set('database.connections.onidex', $sqlite);

        return $app;
    }
}
