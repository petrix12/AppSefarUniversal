<?php

namespace Tests;

use Illuminate\Foundation\Testing\TestCase as BaseTestCase;

abstract class TestCase extends BaseTestCase
{
    use CreatesApplication;

    protected function setUp(): void
    {
        parent::setUp();
        // Feature fixtures use different minimal schemas. Eloquent otherwise
        // reuses the first schema's mass-assignment column cache across tests.
        (new \ReflectionProperty(\Illuminate\Database\Eloquent\Model::class, 'guardableColumns'))->setValue(null, []);
        \Illuminate\Support\Facades\Http::preventStrayRequests();
        if (\Illuminate\Support\Facades\Schema::hasTable('roles')) {
            // User's creation hook assigns this application role, including in
            // the framework's full-schema authentication/account fixtures.
            \Spatie\Permission\Models\Role::findOrCreate('Cliente', 'web');
        }
    }
}
