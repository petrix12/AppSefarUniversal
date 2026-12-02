<?php

namespace Tests\Feature;

use App\Http\Controllers\CrmActivityController;
use App\Models\CrmActivity;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class CrmActivityFollowUpTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Schema::dropIfExists('crm_activities');
        Schema::dropIfExists('leads');
        Schema::create('crm_activities', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('lead_id')->nullable();
            $table->unsignedBigInteger('client_id')->nullable();
            $table->unsignedBigInteger('created_by_user_id')->nullable();
            $table->string('type', 32)->nullable();
            $table->string('subject')->nullable();
            $table->text('details')->nullable();
            $table->timestamp('occurred_at')->nullable();
            $table->timestamp('follow_up_at')->nullable();
            $table->timestamps();
        });
        Schema::create('leads', function (Blueprint $table): void {
            $table->id();
        });
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        Schema::dropIfExists('crm_activities');
        Schema::dropIfExists('leads');
        parent::tearDown();
    }

    public function test_completion_migration_preserves_existing_follow_up_dates(): void
    {
        DB::table('crm_activities')->insert([
            'lead_id' => null,
            'follow_up_at' => '2026-12-05 10:00:00',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $migration = require database_path('migrations/2026_12_02_120000_add_follow_up_completion_to_crm_activities.php');
        $migration->up();

        $activity = CrmActivity::firstOrFail();
        $this->assertSame('2026-12-05 10:00:00', $activity->follow_up_at->format('Y-m-d H:i:s'));
        $this->assertNull($activity->follow_up_completed_at);
    }

    public function test_pending_follow_up_scope_excludes_completed_and_missing_dates(): void
    {
        $this->addCompletionColumn();
        DB::table('crm_activities')->insert([
            ['lead_id' => null, 'follow_up_at' => '2026-12-05 10:00:00', 'follow_up_completed_at' => null, 'created_at' => now(), 'updated_at' => now()],
            ['lead_id' => null, 'follow_up_at' => '2026-12-05 11:00:00', 'follow_up_completed_at' => '2026-12-04 11:00:00', 'created_at' => now(), 'updated_at' => now()],
            ['lead_id' => null, 'follow_up_at' => null, 'follow_up_completed_at' => null, 'created_at' => now(), 'updated_at' => now()],
        ]);

        $this->assertSame([1], CrmActivity::pendingFollowUp()->pluck('id')->all());
    }

    public function test_completion_is_idempotent_and_only_sets_completion_once(): void
    {
        $this->addCompletionColumn();
        $id = DB::table('crm_activities')->insertGetId([
            'lead_id' => null,
            'follow_up_at' => '2026-12-05 10:00:00',
            'follow_up_completed_at' => null,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $controller = app(CrmActivityController::class);

        Carbon::setTestNow('2026-12-02 10:00:00');
        $controller->completeFollowUp(Request::create('/', 'PATCH', ['follow_up_at' => '2026-12-05 10:00:00']), CrmActivity::findOrFail($id));
        $firstCompletion = CrmActivity::findOrFail($id)->follow_up_completed_at;

        Carbon::setTestNow('2026-12-02 10:05:00');
        $controller->completeFollowUp(Request::create('/', 'PATCH', ['follow_up_at' => '2026-12-05 10:00:00']), CrmActivity::findOrFail($id));

        $this->assertSame('2026-12-02 10:00:00', $firstCompletion->format('Y-m-d H:i:s'));
        $this->assertSame($firstCompletion->timestamp, CrmActivity::findOrFail($id)->follow_up_completed_at->timestamp);
    }

    public function test_editing_same_follow_up_keeps_completion_and_changing_it_resets_completion(): void
    {
        $this->addCompletionColumn();
        DB::table('leads')->insert(['id' => 10]);
        $id = DB::table('crm_activities')->insertGetId([
            'lead_id' => 10,
            'follow_up_at' => '2026-12-05 10:00:00',
            'follow_up_completed_at' => '2026-12-02 09:00:00',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $controller = app(CrmActivityController::class);

        $request = fn (string $date) => Request::create('/', 'PUT', [
            'type' => 'call', 'subject' => 'Seguimiento', 'details' => '',
            'occurred_at' => '2026-12-01 10:00', 'follow_up_at' => $date,
            'lead_id' => 10, 'client_id' => '',
            'follow_up_completed_at' => '2030-01-01 00:00:00',
        ]);

        $controller->update($request('2026-12-05 10:00'), CrmActivity::findOrFail($id));
        $this->assertSame('2026-12-02 09:00:00', CrmActivity::findOrFail($id)->follow_up_completed_at->format('Y-m-d H:i:s'));

        $controller->update($request('2026-12-05 10:30'), CrmActivity::findOrFail($id));
        $this->assertNull(CrmActivity::findOrFail($id)->follow_up_completed_at);
    }

    public function test_edit_uses_current_completion_state_and_preserves_omitted_follow_up(): void
    {
        $this->addCompletionColumn();
        DB::table('leads')->insert(['id' => 10]);
        $id = DB::table('crm_activities')->insertGetId([
            'lead_id' => 10, 'follow_up_at' => '2026-12-05 10:00:00',
            'follow_up_completed_at' => null, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $stale = CrmActivity::findOrFail($id);
        DB::table('crm_activities')->where('id', $id)->update(['follow_up_completed_at' => '2026-12-02 09:00:00']);
        $controller = app(CrmActivityController::class);
        $payload = ['type' => 'call', 'subject' => 'Detalle actualizado', 'occurred_at' => '2026-12-01 10:00', 'lead_id' => 10];
        $controller->update(Request::create('/', 'PUT', $payload), $stale);
        $this->assertNotNull($stale->fresh()->follow_up_completed_at);

        $payload['follow_up_at'] = '2026-12-05 11:00';
        $controller->update(Request::create('/', 'PUT', $payload), $stale);
        $this->assertNull($stale->fresh()->follow_up_completed_at);
        $this->assertSame('2026-12-05 11:00:00', $stale->fresh()->follow_up_at->format('Y-m-d H:i:s'));
    }

    private function addCompletionColumn(): void
    {
        Schema::table('crm_activities', function (Blueprint $table): void {
            $table->timestamp('follow_up_completed_at')->nullable();
        });
    }
}
