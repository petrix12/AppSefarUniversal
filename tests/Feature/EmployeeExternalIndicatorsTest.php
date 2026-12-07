<?php

namespace Tests\Feature;

use App\Models\OrganizationPosition;
use App\Services\EmployeeExternalIndicators;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class EmployeeExternalIndicatorsTest extends TestCase
{
    private string $originalConnection;

    protected function setUp(): void
    {
        parent::setUp();
        $this->originalConnection = config('database.default');
        config(['database.connections.employee_external_indicators_test' => [
            'driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '', 'foreign_key_constraints' => true,
        ]]);
        DB::purge('employee_external_indicators_test');
        config(['database.default' => 'employee_external_indicators_test']);
        Http::preventStrayRequests();
    }

    protected function tearDown(): void
    {
        DB::disconnect('employee_external_indicators_test');
        DB::purge('employee_external_indicators_test');
        config(['database.default' => $this->originalConnection]);
        parent::tearDown();
    }

    public function test_missing_snapshots_or_employee_links_do_not_report_false_zeros(): void
    {
        $result = app(EmployeeExternalIndicators::class)->forPosition(new OrganizationPosition());

        $this->assertSame(['hubspot', 'monday', 'teamleader'], array_keys($result));
        foreach ($result as $entry) {
            $this->assertSame([], $entry['metrics']);
            $this->assertNull($entry['updated_at']);
        }
    }

    public function test_existing_snapshots_without_employee_links_do_not_report_false_zeros(): void
    {
        Schema::create('negocios', function (Blueprint $table): void {
            $table->id();
            $table->string('hubspot_id')->nullable();
            $table->string('hubspot_owner_id')->nullable();
        });
        $position = (new OrganizationPosition())->forceFill(['user_id' => null]);
        $result = app(EmployeeExternalIndicators::class)->forPosition($position);

        foreach ($result as $entry) {
            $this->assertSame([], $entry['metrics']);
        }
        $this->assertSame('Sin datos locales atribuibles', $result['hubspot']['status']);
    }

    public function test_hubspot_user_identity_is_not_reused_as_a_position_identity(): void
    {
        Schema::create('negocios', function (Blueprint $table): void {
            $table->id();
            $table->string('hubspot_id')->nullable();
            $table->string('hubspot_owner_id')->nullable();
        });
        \DB::table('negocios')->insert(['hubspot_id' => 'd1', 'hubspot_owner_id' => 'shared-owner']);
        $position = (new OrganizationPosition())->forceFill(['hubspot_employee_id' => null]);
        $position->setRelation('user', (object) ['hubspot_owner_id' => 'shared-owner']);

        $result = app(EmployeeExternalIndicators::class)->forPosition($position);

        $this->assertSame([], $result['hubspot']['metrics']);
        $this->assertSame('Sin datos locales atribuibles', $result['hubspot']['status']);
    }

    public function test_it_counts_canonical_hubspot_deals_monday_items_and_teamleader_statuses(): void
    {
        Schema::create('negocios', function (Blueprint $table): void {
            $table->id();
            $table->string('hubspot_id')->nullable();
            $table->string('hubspot_owner_id')->nullable();
            $table->string('dealstage')->nullable();
            $table->timestamps();
        });
        Schema::create('monday_boards', function (Blueprint $table): void {
            $table->string('id')->primary();
            $table->string('state')->nullable();
            $table->timestamp('remote_deleted_at')->nullable();
            $table->string('object_type')->nullable();
        });
        Schema::create('monday_items', function (Blueprint $table): void {
            $table->string('id')->primary();
            $table->string('board_id');
            $table->string('state')->nullable();
            $table->timestamp('last_synced_at')->nullable();
            $table->timestamp('remote_deleted_at')->nullable();
            $table->softDeletes();
        });
        Schema::create('monday_item_values', function (Blueprint $table): void {
            $table->id();
            $table->string('item_id');
            $table->json('value')->nullable();
        });
        foreach (['tl_deals', 'tl_projects'] as $tableName) {
            Schema::create($tableName, function (Blueprint $table): void {
                $table->string('id')->primary();
                $table->string('responsible_user_id')->nullable();
                $table->string('status')->nullable();
            });
        }

        \DB::table('negocios')->insert([
            ['id' => 1, 'hubspot_id' => 'deal-1', 'hubspot_owner_id' => 'hs-7', 'dealstage' => 'old', 'updated_at' => '2026-01-01', 'created_at' => '2026-01-01'],
            ['id' => 2, 'hubspot_id' => 'deal-1', 'hubspot_owner_id' => 'other', 'dealstage' => 'proposal', 'updated_at' => '2026-02-01', 'created_at' => '2026-01-01'],
            ['id' => 3, 'hubspot_id' => 'deal-2', 'hubspot_owner_id' => 'hs-7', 'dealstage' => 'proposal', 'updated_at' => '2026-01-15', 'created_at' => '2026-01-01'],
            ['id' => 4, 'hubspot_id' => 'deal-3', 'hubspot_owner_id' => 'other', 'dealstage' => 'old', 'updated_at' => null, 'created_at' => '2026-01-01'],
            ['id' => 5, 'hubspot_id' => 'deal-3', 'hubspot_owner_id' => 'hs-7', 'dealstage' => 'proposal', 'updated_at' => null, 'created_at' => '2026-01-01'],
            ['id' => 6, 'hubspot_id' => 'deal-4', 'hubspot_owner_id' => 'hs-7', 'dealstage' => 'old', 'updated_at' => null, 'created_at' => '2026-01-01'],
            ['id' => 7, 'hubspot_id' => 'deal-4', 'hubspot_owner_id' => 'other', 'dealstage' => 'proposal', 'updated_at' => '2026-03-01', 'created_at' => '2026-01-01'],
        ]);
        \DB::table('monday_boards')->insert([
            ['id' => 'active', 'state' => 'active', 'remote_deleted_at' => null, 'object_type' => null],
            ['id' => 'archived', 'state' => 'archived', 'remote_deleted_at' => null, 'object_type' => null],
            ['id' => 'remote-deleted', 'state' => 'active', 'remote_deleted_at' => '2026-02-01', 'object_type' => null],
        ]);
        foreach ([
            ['id' => 'one', 'board_id' => 'active', 'state' => 'active', 'last_synced_at' => '2026-02-01'],
            ['id' => 'deleted', 'board_id' => 'active', 'state' => 'active', 'deleted_at' => '2026-02-01'],
            ['id' => 'archived', 'board_id' => 'archived', 'state' => 'active'],
            ['id' => 'inactive', 'board_id' => 'active', 'state' => 'archived'],
            ['id' => 'remote-deleted', 'board_id' => 'active', 'state' => 'active', 'remote_deleted_at' => '2026-02-01'],
            ['id' => 'on-deleted-board', 'board_id' => 'remote-deleted', 'state' => 'active'],
        ] as $item) {
            \DB::table('monday_items')->insert($item);
        }
        $numericAssignment = json_encode(['personsAndTeams' => [['id' => 21, 'kind' => 'person'], ['id' => 21, 'kind' => 'team']]]);
        $stringAssignment = json_encode(['personsAndTeams' => [['id' => '21', 'kind' => 'person']]]);
        foreach (['one', 'deleted', 'archived', 'inactive', 'remote-deleted', 'on-deleted-board'] as $id) {
            \DB::table('monday_item_values')->insert([
                ['item_id' => $id, 'value' => $numericAssignment],
                ['item_id' => $id, 'value' => $stringAssignment],
            ]);
        }
        \DB::table('tl_deals')->insert([
            ['id' => 'd1', 'responsible_user_id' => 'tl-3', 'status' => 'open'],
            ['id' => 'd2', 'responsible_user_id' => 'tl-3', 'status' => 'won'],
            ['id' => 'd3', 'responsible_user_id' => 'other', 'status' => 'open'],
        ]);
        \DB::table('tl_projects')->insert([
            ['id' => 'p1', 'responsible_user_id' => 'tl-3', 'status' => 'active'],
            ['id' => 'p2', 'responsible_user_id' => 'tl-3', 'status' => 'crm_deleted'],
            ['id' => 'p3', 'responsible_user_id' => 'tl-3', 'status' => 'crm_excluded'],
            ['id' => 'p4', 'responsible_user_id' => 'tl-3', 'status' => null],
            ['id' => 'p5', 'responsible_user_id' => 'other', 'status' => 'active'],
        ]);

        $position = (new OrganizationPosition())->forceFill(['hubspot_employee_id' => 'hs-7', 'monday_employee_id' => '21', 'teamleader_employee_id' => 'tl-3']);
        $result = app(EmployeeExternalIndicators::class)->forPosition($position);

        $this->assertSame(2, $result['hubspot']['metrics'][0]['value']);
        $this->assertSame('2026-01-15', $result['hubspot']['updated_at']);
        $this->assertStringContainsString('no la sincronización', $result['hubspot']['note']);
        $this->assertSame(1, $result['monday']['metrics'][0]['value']);
        $this->assertSame(6, count($result['teamleader']['metrics']));
        $this->assertSame(2, $result['teamleader']['metrics'][0]['value']);
        $this->assertSame(1, $result['teamleader']['metrics'][1]['value']);
        $this->assertSame(2, $result['teamleader']['metrics'][3]['value']);
    }
}
