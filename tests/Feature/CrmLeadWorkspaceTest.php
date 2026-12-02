<?php

namespace Tests\Feature;

use App\Http\Middleware\AuditRequests;
use App\Models\{CrmActivity, CrmQuote, Lead, User};
use Carbon\Carbon;
use Illuminate\Support\Facades\{DB, Http, Mail, Queue};
use Spatie\Permission\Models\{Permission, Role};
use Tests\TestCase;

class CrmLeadWorkspaceTest extends TestCase
{
    use \Tests\Concerns\RegistrationSchema;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:',
            'cache.default' => 'array', 'session.driver' => 'array', 'crm_sync.hubspot.outbound_enabled' => false]);
        DB::purge('sqlite');
        $this->withoutMiddleware(AuditRequests::class);
        Http::preventStrayRequests();
        Mail::fake();
        Queue::fake();
        Carbon::setTestNow(Carbon::parse('2026-12-02T12:00:00Z'));
        $this->createRegistrationSchema();
        $this->artisan('migrate', ['--path' => [
            'database/migrations/2026_11_23_090000_create_leads_table.php',
            'database/migrations/2026_11_23_110000_create_crm_activities_and_quotes.php',
            'database/migrations/2026_12_02_120000_add_follow_up_completion_to_crm_activities.php',
            'database/migrations/2026_12_02_130000_add_soft_deletes_to_crm_quotes.php',
        ]])->assertExitCode(0);
        Role::findOrCreate('Administrador');
        Permission::findOrCreate('administrador');
        Role::findByName('Administrador')->givePermissionTo('administrador');
        $this->admin = User::factory()->create()->syncRoles(['Administrador']);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function activity(Lead $lead, ?string $due, array $attributes = []): CrmActivity
    {
        $activity = CrmActivity::create($attributes + [
            'lead_id' => $lead->id, 'created_by_user_id' => $this->admin->id,
            'type' => 'call', 'subject' => 'Seguimiento '.$lead->nombre,
            'occurred_at' => now()->subDays(2), 'follow_up_at' => $due,
        ]);
        if (isset($attributes['follow_up_completed_at'])) {
            $activity->forceFill(['follow_up_completed_at' => $attributes['follow_up_completed_at']])->save();
        }
        return $activity;
    }

    public function test_lead_list_prioritizes_the_earliest_pending_follow_up_once_per_lead(): void
    {
        $unscheduled = Lead::create(['nombre' => 'Sin seguimiento']);
        $upcoming = Lead::create(['nombre' => 'Próximo']);
        $overdue = Lead::create(['nombre' => 'Vencido']);
        $this->activity($upcoming, now()->addDay()->toDateTimeString());
        $this->activity($overdue, now()->subHour()->toDateTimeString());
        $this->activity($overdue, now()->addHours(2)->toDateTimeString());
        $done = $this->activity($unscheduled, now()->subDays(2)->toDateTimeString());
        $done->forceFill(['follow_up_completed_at' => now()])->save();
        $list = $this->actingAs($this->admin)->get(route('crm.leads.index'))->assertOk()
            ->assertSee('Mis leads')->assertSee('Ver ficha')->viewData('leads');
        $this->assertSame([$overdue->id, $upcoming->id, $unscheduled->id], $list->modelKeys());
        $this->assertSame(3, $list->total());
        $this->assertTrue($list->first()->next_follow_up_at->equalTo(now()->subHour()));
        $this->assertNull($list->last()->next_follow_up_at);
        $this->assertNotNull($list->last()->last_activity_at);
        $this->assertDatabaseCount('crm_activities', 4);
        Http::assertNothingSent();
    }

    public function test_filters_combine_owner_source_stage_status_search_and_pending_dates(): void
    {
        $other = User::factory()->create()->syncRoles(['Administrador']);
        $mine = Lead::create(['nombre' => 'Ana Formulario', 'user_id' => $this->admin->id,
            'origen' => 'Formulario', 'etapa' => 'contactado', 'estado' => 'abierto']);
        $someoneElse = Lead::create(['nombre' => 'Otra persona', 'user_id' => $other->id, 'origen' => 'WhatsApp']);
        $unassigned = Lead::create(['nombre' => 'Sin asignar']);
        $lost = Lead::create(['nombre' => 'Perdido', 'user_id' => $this->admin->id, 'estado' => 'perdido']);
        $this->activity($mine, now()->subMinute()->toDateTimeString());
        $this->activity($someoneElse, now()->addDay()->toDateTimeString());
        $base = route('crm.leads.index');
        $this->actingAs($this->admin);
        $result = $this->get($base.'?'.http_build_query(['responsable' => 'mine', 'origen' => 'Formulario',
            'etapa' => 'contactado', 'q' => 'Ana', 'seguimiento' => 'overdue']))->assertOk()->viewData('leads');
        $this->assertSame([$mine->id], $result->modelKeys());
        $this->assertSame([$someoneElse->id], $this->get($base.'?responsable='.$other->id)->viewData('leads')->modelKeys());
        $this->assertSame([$unassigned->id], $this->get($base.'?responsable=unassigned')->viewData('leads')->modelKeys());
        $this->assertSame([$unassigned->id], $this->get($base.'?seguimiento=none')->viewData('leads')->modelKeys());
        $this->assertSame([$someoneElse->id], $this->get($base.'?seguimiento=upcoming')->viewData('leads')->modelKeys());
        $this->assertSame([$lost->id], $this->get($base.'?estado=perdido')->viewData('leads')->modelKeys());
        $this->assertSame(4, $this->get($base.'?estado=')->viewData('leads')->total());
    }

    public function test_today_filter_uses_the_viewer_timezone_and_keeps_it_when_paginating(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-02T23:30:00Z'));
        $madridToday = Lead::create(['nombre' => 'Hoy Madrid']);
        $bogotaToday = Lead::create(['nombre' => 'Hoy Bogotá']);
        $this->activity($madridToday, Carbon::parse('2026-12-03T00:15:00Z')->timezone(config('app.timezone'))->toDateTimeString());
        $this->activity($bogotaToday, Carbon::parse('2026-12-02T21:00:00Z')->timezone(config('app.timezone'))->toDateTimeString());
        $this->actingAs($this->admin);
        foreach (['Europe/Madrid' => [$madridToday->id], 'America/Bogota' => [$bogotaToday->id, $madridToday->id]] as $zone => $expected) {
            $list = $this->get(route('crm.leads.index', ['seguimiento' => 'today', 'timezone' => $zone]))
                ->assertOk()->viewData('leads');
            $this->assertSame($expected, $list->modelKeys());
            $this->assertStringContainsString(http_build_query(['timezone' => $zone]), $list->url(2));
        }
    }

    public function test_lead_profile_shows_only_its_activity_quotes_and_earliest_pending_action(): void
    {
        $lead = Lead::create(['nombre' => 'Lead principal', 'user_id' => $this->admin->id, 'origen' => 'Referido']);
        $other = Lead::create(['nombre' => 'Otro lead']);
        $next = $this->activity($lead, now()->addHour()->toDateTimeString(), ['subject' => 'Llamar a Ana', 'details' => '<script>unsafe()</script>']);
        $this->activity($lead, now()->subHour()->toDateTimeString(), ['follow_up_completed_at' => now(), 'subject' => 'Seguimiento anterior']);
        $this->activity($other, now()->subDay()->toDateTimeString(), ['subject' => 'Actividad ajena']);
        foreach ([[$lead, 'COT-ANA'], [$other, 'COT-OTRO']] as [$person, $number]) {
            CrmQuote::create(['lead_id' => $person->id, 'quote_number' => $number, 'title' => 'Recurso de Alzada',
                'total' => '2205.00', 'currency' => 'EUR', 'status' => 'sent']);
        }
        $response = $this->actingAs($this->admin)->get(route('crm.leads.show', $lead))->assertOk()
            ->assertSee('Llamar a Ana')->assertSee('COT-ANA')->assertSee('Completado')
            ->assertDontSee('Actividad ajena')->assertDontSee('COT-OTRO')->assertDontSee('<script>unsafe()</script>', false);
        $this->assertSame($next->id, $response->viewData('nextFollowUp')->id);
        $this->assertSame(2, $response->viewData('activities')->total());
        $this->assertSame(1, $response->viewData('quotes')->total());
        $this->assertDatabaseCount('crm_activities', 3);
        Http::assertNothingSent();
    }

    public function test_profile_paginates_activity_and_quotes_independently_and_supports_empty_leads(): void
    {
        $lead = Lead::create(['nombre' => 'Sin historial']);
        $this->actingAs($this->admin)->get(route('crm.leads.show', $lead))->assertOk()
            ->assertSee('Sin seguimiento pendiente.')->assertSee('Todavía no hay actividades')->assertSee('Todavía no hay presupuestos');
        for ($index = 1; $index <= 12; $index++) {
            $this->activity($lead, null, ['subject' => 'Actividad '.$index]);
            CrmQuote::create(['lead_id' => $lead->id, 'quote_number' => 'COT-'.$index, 'title' => 'Propuesta '.$index]);
        }
        $page = $this->get(route('crm.leads.show', ['lead' => $lead, 'activities_page' => 2, 'quotes_page' => 1]))->assertOk();
        $this->assertCount(2, $page->viewData('activities'));
        $this->assertCount(10, $page->viewData('quotes'));
        $this->get(route('crm.leads.show', 99999))->assertNotFound();
    }

    public function test_lead_workspace_requires_existing_admin_permission_and_valid_filters(): void
    {
        $lead = Lead::create(['nombre' => 'Restringido']);
        foreach (['crm.leads.index', 'crm.leads.show'] as $route) {
            $url = $route === 'crm.leads.index' ? route($route) : route($route, $lead);
            $this->get($url)->assertRedirect(route('login'));
            $this->actingAs(User::factory()->create())->get($url)->assertForbidden();
            auth()->logout();
        }
        $this->actingAs($this->admin);
        foreach (['responsable' => 'other', 'seguimiento' => 'invalid', 'timezone' => 'Invalid/Zone', 'q' => ['array']] as $key => $value) {
            $this->getJson(route('crm.leads.index', [$key => $value]))->assertUnprocessable();
        }
    }

    public function test_follow_up_can_be_scheduled_in_local_time_completed_once_and_rescheduled(): void
    {
        $lead = Lead::create(['nombre' => 'Lead con seguimiento']);
        $payload = ['lead_id' => $lead->id, 'type' => 'call', 'subject' => 'Confirmar interés',
            'occurred_at' => '2026-12-02T10:00', 'follow_up_at' => '2026-12-02T14:00',
            'timezone' => 'Europe/Madrid', 'follow_up_completed_at' => '2030-01-01'];
        $this->actingAs($this->admin)->post(route('crm.activities.store'), $payload)
            ->assertRedirect(route('crm.leads.show', $lead));
        $activity = CrmActivity::sole();
        $this->assertSame('2026-12-02T13:00:00+00:00', $activity->follow_up_at->copy()->utc()->toIso8601String());
        $this->assertNull($activity->follow_up_completed_at);
        $this->withSession(['kalendia_timezone' => 'Europe/Madrid'])->get(route('crm.activities.edit', $activity))
            ->assertOk()->assertSee('2026-12-02T14:00');
        $completeUrl = route('crm.activities.follow-up.complete', $activity);
        $expected = ['follow_up_at' => $activity->follow_up_at->toIso8601String()];
        $this->patch($completeUrl, $expected)->assertRedirect(route('crm.leads.show', $lead));
        $completedAt = $activity->fresh()->follow_up_completed_at;
        $this->assertNotNull($completedAt);
        $this->travel(1)->minutes();
        $this->patch($completeUrl, $expected)->assertRedirect();
        $this->assertTrue($completedAt->equalTo($activity->fresh()->follow_up_completed_at));
        $this->assertTrue($activity->follow_up_at->equalTo($activity->fresh()->follow_up_at));
        $this->assertNull($this->get(route('crm.leads.show', $lead))->viewData('nextFollowUp'));
        $this->assertNull($this->get(route('crm.leads.index'))->viewData('leads')->first()->next_follow_up_at);

        $this->put(route('crm.activities.update', $activity), $payload)->assertRedirect();
        $this->assertTrue($completedAt->equalTo($activity->fresh()->follow_up_completed_at));
        $payload['follow_up_at'] = '2026-12-02T15:00';
        $this->put(route('crm.activities.update', $activity), $payload)->assertRedirect();
        $this->assertNull($activity->fresh()->follow_up_completed_at);
        $this->patch($completeUrl, $expected)->assertConflict();
        $this->assertNull($activity->fresh()->follow_up_completed_at);
        Http::assertNothingSent();
    }

    public function test_completing_follow_up_requires_authorization_and_expected_date(): void
    {
        $lead = Lead::create(['nombre' => 'Seguimiento privado']);
        $activity = $this->activity($lead, now()->addDay()->toDateTimeString());
        $url = route('crm.activities.follow-up.complete', $activity);
        $data = ['follow_up_at' => $activity->follow_up_at->toIso8601String()];
        $this->patch($url, $data)->assertRedirect(route('login'));
        $this->actingAs(User::factory()->create())->patch($url, $data)->assertForbidden();
        $this->actingAs($this->admin)->patchJson($url)->assertUnprocessable();
        $this->assertNull($activity->fresh()->follow_up_completed_at);
    }
}
