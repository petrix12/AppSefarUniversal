<?php

namespace Tests\Feature;

use App\Models\User;
use App\Models\Task;
use Illuminate\Support\Carbon;
use App\Services\EmployeeIndicators;
use Carbon\CarbonImmutable;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class EmployeeIndicatorsTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:']);
        DB::purge('sqlite');
        Http::preventStrayRequests();
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-07 16:00:00', 'America/Caracas'));
    }

    protected function tearDown(): void
    {
        CarbonImmutable::setTestNow();
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_missing_sources_are_unavailable_instead_of_zero(): void
    {
        $result = app(EmployeeIndicators::class)->forUser((new User())->forceFill(['id' => 7]));
        foreach (['tasks', 'logins', 'activities', 'quotes', 'payments', 'kanban_assigned', 'tasks_completed_in_period', 'messages_sent'] as $key) {
            $this->assertNull($result[$key]);
        }
    }

    public function test_metrics_are_scoped_by_employee_period_status_and_currency(): void
    {
        Schema::create('employee_login_events', function (Blueprint $table): void {
            $table->id(); $table->unsignedBigInteger('user_id'); $table->timestamp('logged_in_at');
        });
        Schema::create('tasks', function (Blueprint $table): void {
            $table->id(); $table->unsignedBigInteger('user_id'); $table->string('status');
        });
        Schema::create('crm_activities', function (Blueprint $table): void {
            $table->id(); $table->unsignedBigInteger('created_by_user_id'); $table->string('type'); $table->timestamp('occurred_at');
        });
        Schema::create('crm_quotes', function (Blueprint $table): void {
            $table->id(); $table->unsignedBigInteger('created_by_user_id'); $table->string('status'); $table->timestamps(); $table->softDeletes();
        });
        Schema::create('crm_quote_payment_orders', function (Blueprint $table): void {
            $table->id(); $table->unsignedBigInteger('crm_quote_id'); $table->string('status'); $table->string('currency');
            $table->decimal('amount', 12, 2); $table->timestamp('paid_at')->nullable();
        });
        Schema::create('kanban_cards', function (Blueprint $table): void {
            $table->id(); $table->unsignedBigInteger('assigned_to_user_id')->nullable();
        });
        DB::table('employee_login_events')->insert([
            ['user_id' => 7, 'logged_in_at' => '2026-12-01 12:00:00'],
            ['user_id' => 7, 'logged_in_at' => '2026-10-01 12:00:00'],
            ['user_id' => 8, 'logged_in_at' => '2026-12-01 12:00:00'],
            // In Caracas the 30-day range starts Nov 8 at 00:00 (Nov 7 at 23:00 in app timezone).
            ['user_id' => 7, 'logged_in_at' => '2026-11-07 23:00:00'],
            ['user_id' => 7, 'logged_in_at' => '2026-11-07 22:59:59'],
        ]);
        DB::table('tasks')->insert([['user_id' => 7, 'status' => 'completed'], ['user_id' => 7, 'status' => 'pending'], ['user_id' => 8, 'status' => 'completed']]);
        foreach ([['call', 7, '2026-12-01'], ['note', 7, '2026-12-01'], ['email', 7, '2026-10-01'], ['whatsapp', 8, '2026-12-01']] as [$type, $owner, $date]) {
            DB::table('crm_activities')->insert(['created_by_user_id' => $owner, 'type' => $type, 'occurred_at' => $date.' 12:00:00']);
        }
        foreach ([[1, 7, null], [2, 8, null], [3, 7, '2026-12-02']] as [$id, $owner, $deleted]) {
            DB::table('crm_quotes')->insert(['id' => $id, 'created_by_user_id' => $owner, 'status' => 'paid', 'created_at' => '2026-12-01 12:00:00', 'deleted_at' => $deleted]);
        }
        foreach ([[1, 'paid', 'EUR', 100, '2026-12-02'], [1, 'paid', 'USD', 50, '2026-12-02'], [1, 'pending', 'EUR', 999, null], [1, 'paid', 'EUR', 200, '2026-10-01'], [2, 'paid', 'EUR', 300, '2026-12-02'], [3, 'paid', 'EUR', 400, '2026-12-02']] as [$quote, $status, $currency, $amount, $date]) {
            DB::table('crm_quote_payment_orders')->insert(['crm_quote_id' => $quote, 'status' => $status, 'currency' => $currency, 'amount' => $amount, 'paid_at' => $date ? $date.' 12:00:00' : null]);
        }
        DB::table('kanban_cards')->insert([['assigned_to_user_id' => 7], ['assigned_to_user_id' => 8], ['assigned_to_user_id' => null]]);

        $result = app(EmployeeIndicators::class)->forUser((new User())->forceFill(['id' => 7]));
        $this->assertSame(2, $result['logins']);
        $this->assertSame(1, $result['tasks']['completed']);
        $this->assertSame(['call' => 1], $result['activities']);
        $this->assertSame(['paid' => 1], $result['quotes']);
        $this->assertSame(1, $result['kanban_assigned']);
        $this->assertEquals(['EUR' => 100, 'USD' => 50], $result['payments']->pluck('total', 'currency')->all());
        Http::assertNothingSent();
    }
    public function test_task_completion_is_recorded_at_transition_and_retains_original_assignee(): void
    {
        Schema::create('tasks', function (Blueprint $table): void {
            $table->id(); $table->unsignedBigInteger('user_id')->nullable();
            $table->string('title')->nullable(); $table->string('status'); $table->timestamps();
        });
        $migration = require database_path('migrations/2026_12_08_100000_add_task_completion_tracking.php');
        $migration->up();
        Carbon::setTestNow('2026-12-02 12:00:00');
        $task = Task::create(['user_id' => 7, 'status' => Task::STATUS_PENDING]);
        $this->assertNull($task->completed_at);
        $task->update(['status' => Task::STATUS_COMPLETED]);
        $this->assertSame(7, $task->fresh()->completed_by_user_id);
        $this->assertSame('2026-12-02 12:00:00', $task->fresh()->completed_at->format('Y-m-d H:i:s'));
        Carbon::setTestNow('2026-12-03 12:00:00');
        $task->update(['user_id' => 8, 'title' => 'Reasignada después de completar']);
        $this->assertSame(7, $task->fresh()->completed_by_user_id);
        $this->assertSame(1, app(EmployeeIndicators::class)->forUser((new User())->forceFill(['id' => 7]))['tasks_completed_in_period']);
        $this->assertSame(0, app(EmployeeIndicators::class)->forUser((new User())->forceFill(['id' => 8]))['tasks_completed_in_period']);
        $task->update(['status' => Task::STATUS_IN_PROGRESS]);
        $this->assertNull($task->fresh()->completed_at);
        $this->assertNull($task->fresh()->completed_by_user_id);
        $task->update(['status' => Task::STATUS_COMPLETED]);
        $this->assertSame(8, $task->fresh()->completed_by_user_id);
        $migration->down();
        $this->assertFalse(Schema::hasColumn('tasks', 'completed_at'));
    }

    public function test_historical_completion_is_not_invented_and_sent_messages_have_separate_attribution(): void
    {
        Schema::create('tasks', function (Blueprint $table): void {
            $table->id(); $table->unsignedBigInteger('user_id'); $table->string('title')->nullable();
            $table->string('status'); $table->timestamps();
        });
        DB::table('tasks')->insert(['user_id' => 7, 'status' => 'completed', 'updated_at' => '2026-12-01']);
        (require database_path('migrations/2026_12_08_100000_add_task_completion_tracking.php'))->up();
        Task::firstOrFail()->update(['title' => 'Edición de tarea histórica']);
        $this->assertNull(Task::firstOrFail()->completed_at);
        Schema::create('communication_messages', function (Blueprint $table): void {
            $table->id(); $table->unsignedBigInteger('created_by'); $table->string('direction');
            $table->string('status'); $table->timestamp('sent_at')->nullable();
        });
        foreach ([[7, 'out', 'sent', '2026-12-01'], [7, 'out', 'pending', null],
            [8, 'out', 'sent', '2026-12-01'], [7, 'in', 'sent', '2026-12-01'],
            [7, 'out', 'sent', '2026-10-01'], [7, 'out', 'failed', '2026-12-01']] as [$author, $direction, $status, $date]) {
            DB::table('communication_messages')->insert(['created_by' => $author, 'direction' => $direction,
                'status' => $status, 'sent_at' => $date ? $date.' 12:00:00' : null]);
        }
        $result = app(EmployeeIndicators::class)->forUser((new User())->forceFill(['id' => 7]));
        $this->assertSame(0, $result['tasks_completed_in_period']);
        $this->assertSame(1, $result['tasks']['completed']);
        $this->assertSame(1, $result['messages_sent']);
        Http::assertNothingSent();
    }

}
