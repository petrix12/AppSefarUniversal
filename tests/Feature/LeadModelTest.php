<?php

namespace Tests\Feature;

use App\Models\Lead;
use App\Models\User;
use App\Services\LeadConversionService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class LeadModelTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Schema::create('users', function (Blueprint $table) {
            $table->id();
            foreach (['name', 'email', 'passport', 'hs_id'] as $field) $table->string($field)->nullable();
            $table->timestamps();
        });

        $migration = require database_path('migrations/2026_11_23_090000_create_leads_table.php');
        $migration->up();
        $this->artisan('migrate', ['--path' => [
            'database/migrations/2021_03_08_173429_create_permission_tables.php',
            'database/migrations/2026_11_24_150000_create_crm_identity_reviews_table.php',
        ]])->assertSuccessful();
        \Spatie\Permission\Models\Role::findOrCreate('Cliente', 'web');
    }

    protected function tearDown(): void
    {
        Schema::dropIfExists('leads');
        Schema::dropIfExists('users');

        parent::tearDown();
    }

    public function test_lead_defaults_and_conversion_history_are_persisted(): void
    {
        $assigneeId = DB::table('users')->insertGetId([]);
        $convertedUserId = DB::table('users')->insertGetId([]);

        $lead = Lead::create([
            'nombre' => 'Ada Lovelace',
            'email' => 'ada@example.test',
            'user_id' => $assigneeId,
            'converted_user_id' => $convertedUserId,
            'converted_at' => '2026-11-23 12:30:00',
            'estado' => Lead::STATUS_CONVERTED,
        ])->fresh();

        $this->assertSame(Lead::STAGE_NEW, $lead->etapa);
        $this->assertSame(Lead::STATUS_CONVERTED, $lead->estado);
        $this->assertInstanceOf(\Illuminate\Support\Carbon::class, $lead->converted_at);
        $this->assertSame('Ada Lovelace', $lead->nombre);
        $this->assertSame($assigneeId, $lead->assignee->id);
        $this->assertSame($convertedUserId, $lead->convertedUser->id);
        $this->assertDatabaseHas('leads', [
            'id' => $lead->id,
            'converted_user_id' => $convertedUserId,
        ]);
    }

    public function test_ambiguous_registration_matches_remain_in_the_lead_queue_for_review(): void
    {
        $userId = DB::table('users')->insertGetId(['email' => 'cliente@example.test', 'passport' => 'ab12345']);
        $user = User::findOrFail($userId)->syncRoles('Cliente');
        Lead::create(['nombre' => 'Lead por correo', 'email' => 'CLIENTE@example.test', 'hubspot_id' => '101']);
        Lead::create(['nombre' => 'Lead por pasaporte', 'passport' => 'AB12345', 'hubspot_id' => '102']);

        $this->assertSame(0, app(LeadConversionService::class)->convertFor($user));
        $this->assertDatabaseCount('leads', 2);
        $this->assertSame(2, Lead::whereNull('converted_user_id')->where('estado', Lead::STATUS_OPEN)->count());
        $this->assertDatabaseHas('crm_identity_reviews', ['external_id' => '101', 'status' => 'pending',
            'reason_code' => 'registration_matches_multiple_leads']);
        $this->assertDatabaseHas('crm_identity_reviews', ['external_id' => '102', 'status' => 'pending']);
        $this->assertNull($user->fresh()->hs_id);
    }
}
