<?php

namespace Tests\Feature;

use App\Listeners\RecordEmployeeLogin;
use App\Models\User;
use Illuminate\Auth\Events\Login;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class EmployeeLoginTrackingTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:']);
        DB::purge('sqlite');

        Schema::create('users', function (Blueprint $table): void {
            $table->id();
            $table->string('name')->nullable();
            $table->string('email')->nullable();
            $table->string('password')->nullable();
            $table->timestamps();
        });

        require_once database_path('migrations/2021_03_08_173429_create_permission_tables.php');
        (new \CreatePermissionTables())->up();
        Role::create(['name' => 'Cliente', 'guard_name' => 'web']);
        Role::create(['name' => 'Ventas', 'guard_name' => 'web']);
        Role::create(['name' => 'api-staff', 'guard_name' => 'api']);
    }

    protected function tearDown(): void
    {
        Schema::dropIfExists('employee_login_events');
        Schema::dropIfExists('model_has_roles');
        Schema::dropIfExists('role_has_permissions');
        Schema::dropIfExists('model_has_permissions');
        Schema::dropIfExists('permissions');
        Schema::dropIfExists('roles');
        Schema::dropIfExists('users');
        parent::tearDown();
    }

    public function test_each_internal_web_login_creates_an_event(): void
    {
        $this->createEventsTable();
        $user = $this->user('employee@example.test');
        $listener = new RecordEmployeeLogin();
        $user->removeRole('Cliente');
        $user->assignRole(Role::findByName('Ventas', 'web'));

        $listener->handle(new Login('web', $user, false));
        $listener->handle(new Login('web', $user, false));

        $this->assertSame(2, DB::table('employee_login_events')->where('user_id', $user->id)->count());
        $this->assertNotNull(DB::table('employee_login_events')->value('logged_in_at'));
    }

    public function test_clients_are_excluded_even_when_they_also_have_an_internal_role(): void
    {
        $this->createEventsTable();
        $client = $this->user('client@example.test');
        $client->assignRole(Role::findByName('Cliente', 'web'));
        $client->assignRole(Role::findByName('Ventas', 'web'));

        (new RecordEmployeeLogin())->handle(new Login('web', $client, false));

        $this->assertDatabaseCount('employee_login_events', 0);
    }

    public function test_non_web_guards_are_excluded(): void
    {
        $this->createEventsTable();
        $user = $this->user('api-staff@example.test');
        (new RecordEmployeeLogin())->handle(new Login('api', $user, false));

        $this->assertDatabaseCount('employee_login_events', 0);
    }

    public function test_missing_table_does_not_interrupt_login(): void
    {
        $user = $this->user('employee@example.test');

        (new RecordEmployeeLogin())->handle(new Login('web', $user, false));

        $this->assertFalse(Schema::hasTable('employee_login_events'));
    }

    public function test_insert_failure_is_logged_without_breaking_login(): void
    {
        $this->createEventsTable();
        $user = $this->user('employee@example.test');
        $user->removeRole('Cliente');
        $user->assignRole(Role::findByName('Ventas', 'web'));
        DB::unprepared("CREATE TRIGGER reject_employee_login BEFORE INSERT ON employee_login_events BEGIN SELECT RAISE(FAIL, 'rejected'); END");
        Log::shouldReceive('warning')->once()->with('Employee login event could not be recorded.');

        (new RecordEmployeeLogin())->handle(new Login('web', $user, false));

        $this->assertDatabaseCount('employee_login_events', 0);
    }

    private function user(string $email): User
    {
        return User::create(['name' => 'Test User', 'email' => $email]);
    }

    private function createEventsTable(): void
    {
        Schema::create('employee_login_events', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->timestamp('logged_in_at')->index();
            $table->index(['user_id', 'logged_in_at']);
        });
    }
}
