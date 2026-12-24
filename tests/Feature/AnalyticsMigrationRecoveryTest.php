<?php

namespace Tests\Feature;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\{DB, Http, Mail, Queue, Schema};
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class AnalyticsMigrationRecoveryTest extends TestCase
{
    private const MIGRATION = '2026_12_23_120000_create_analytics_reports_and_dashboards';

    protected function setUp(): void
    {
        parent::setUp();
        config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:', 'cache.default' => 'array']);
        DB::purge('sqlite');
        Http::preventStrayRequests(); Mail::fake(); Queue::fake();
        Schema::create('users', fn (Blueprint $table) => $table->id());
        DB::table('users')->insert(['id' => 1]);
    }

    #[DataProvider('existingTables')]
    public function test_pending_migration_resumes_without_overwriting_existing_data(int $tables): void
    {
        $migration = require database_path('migrations/'.self::MIGRATION.'.php');
        $migration->up();
        DB::table('analytics_reports')->insert(['id' => 10, 'created_by_user_id' => 1, 'name' => 'Reporte conservado', 'definition' => '{"source":"clients"}']);
        DB::table('analytics_dashboards')->insert(['id' => 20, 'created_by_user_id' => 1, 'name' => 'Panel conservado']);
        DB::table('analytics_widgets')->insert(['analytics_dashboard_id' => 20, 'analytics_report_id' => 10, 'sort_order' => 7]);
        if ($tables < 3) Schema::drop('analytics_widgets');
        if ($tables < 2) Schema::drop('analytics_dashboards');

        $this->artisan('migrate', ['--path' => 'database/migrations/'.self::MIGRATION.'.php', '--force' => true])->assertSuccessful();
        foreach (['analytics_reports', 'analytics_dashboards', 'analytics_widgets'] as $table) {
            $this->assertTrue(Schema::hasTable($table));
        }
        $this->assertDatabaseHas('analytics_reports', ['id' => 10, 'name' => 'Reporte conservado', 'definition' => '{"source":"clients"}']);
        if ($tables >= 2) $this->assertDatabaseHas('analytics_dashboards', ['id' => 20, 'name' => 'Panel conservado']);
        if ($tables === 3) $this->assertDatabaseHas('analytics_widgets', ['analytics_dashboard_id' => 20, 'analytics_report_id' => 10, 'sort_order' => 7]);
        $this->assertDatabaseHas('migrations', ['migration' => self::MIGRATION]);
        $migration->up();
        $this->assertDatabaseCount('analytics_reports', 1);
        $this->assertDatabaseCount('users', 1);
    }

    public static function existingTables(): array
    {
        return ['reports exist' => [1], 'reports and dashboards exist' => [2], 'all tables exist' => [3]];
    }

    public function test_an_incompatible_existing_table_is_not_silently_accepted(): void
    {
        $migration = require database_path('migrations/'.self::MIGRATION.'.php');
        $migration->up();
        Schema::table('analytics_reports', fn (Blueprint $table) => $table->dropColumn('definition'));

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('analytics_reports existe con una estructura incompatible');
        $migration->up();
    }
}
