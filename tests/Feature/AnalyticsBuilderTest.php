<?php

namespace Tests\Feature;

use App\Http\Middleware\AuditRequests;
use App\Models\User;
use App\Services\{AnalyticsCatalog, AnalyticsQuery};
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\{DB, Http, Mail, Queue, Schema};
use Spatie\Permission\Models\{Permission, Role};
use Tests\TestCase;

class AnalyticsBuilderTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:', 'cache.default' => 'array',
            'session.driver' => 'array', 'app.key' => 'base64:'.base64_encode(str_repeat('a', 32))]);
        DB::purge('sqlite'); Http::preventStrayRequests(); Mail::fake(); Queue::fake();
        $this->withoutMiddleware(AuditRequests::class);
        Schema::create('users', function (Blueprint $table) {
            $table->id(); $table->string('name'); $table->string('email'); $table->string('password')->nullable();
            $table->string('hubspot_owner_id')->nullable(); $table->unsignedBigInteger('owner_id')->nullable(); $table->boolean('is_superadmin')->default(false);
            $table->text('remember_token')->nullable(); $table->text('private_secret')->nullable(); $table->timestamps();
        });
        $this->artisan('migrate', ['--path' => [
            'database/migrations/2021_03_08_173429_create_permission_tables.php',
            'database/migrations/2026_12_23_120000_create_analytics_reports_and_dashboards.php',
        ]])->assertSuccessful();
        Schema::create('hubspot_owners', fn (Blueprint $t) => [$t->string('id')->primary(), $t->string('name')]);
        Schema::create('negocios', function (Blueprint $t) { $t->id(); $t->string('name'); $t->decimal('amount', 12, 2); $t->string('currency'); $t->timestamps(); });
        foreach (['Administrador', 'Empleado', 'Cliente'] as $role) Role::findOrCreate($role);
        Permission::findOrCreate('reportes.index');
        Permission::findOrCreate('reports.build');
    }

    private function user(string $role, array $attributes = []): User
    {
        $id = DB::table('users')->insertGetId($attributes + ['name' => $role, 'email' => uniqid().'@example.test', 'created_at' => now()]);
        $user = User::findOrFail($id); $user->assignRole($role);
        return $user;
    }

    private function definition(array $changes = []): array
    {
        return $changes + ['module' => 'clients', 'columns' => ['name', 'email'], 'filters' => [], 'mode' => 'detail'];
    }

    public function test_guests_employees_and_clients_including_mixed_roles_cannot_run_export_or_save_reports(): void
    {
        $this->postJson(route('analytics.preview'), $this->definition())->assertUnauthorized();
        foreach (['Empleado', 'Cliente'] as $role) {
            $actor = $this->user($role); $actor->givePermissionTo(['reportes.index', 'reports.build']);
            if ($role === 'Cliente') $actor->assignRole('Administrador');
            $this->actingAs($actor)->postJson(route('analytics.preview'), $this->definition())->assertForbidden();
            $this->postJson(route('analytics.export'), $this->definition())->assertForbidden();
            $this->postJson(route('analytics.reports.store'), ['name' => 'Prohibido', 'definition' => $this->definition()])->assertForbidden();
        }
        $this->assertDatabaseCount('analytics_reports', 0);
    }

    public function test_catalog_rejects_credential_fields_unknown_modules_and_sql_input(): void
    {
        $this->actingAs($this->user('Administrador'));
        $catalog = $this->getJson(route('analytics.catalog', 'clients'))->assertOk()->json();
        $fields = array_column($catalog['fields'], 'key');
        $this->assertContains('name', $fields); $this->assertNotContains('password', $fields);
        $this->assertNotContains('private_secret', $fields); $this->assertNotContains('remember_token', $fields);
        foreach (['password', 'private_secret', 'name) UNION SELECT password FROM users --'] as $field) {
            $this->postJson(route('analytics.preview'), $this->definition(['columns' => [$field]]))->assertUnprocessable();
            $this->postJson(route('analytics.preview'), $this->definition(['filters' => [['field' => $field, 'operator' => 'eq', 'value' => 'x']]]))->assertUnprocessable();
        }
        $this->postJson(route('analytics.preview'), $this->definition(['module' => 'users']))->assertUnprocessable();
    }

    public function test_clients_per_owner_counts_only_clients_and_includes_unassigned_clients(): void
    {
        $actor = $this->user('Administrador');
        DB::table('hubspot_owners')->insert(['id' => 'owner-a', 'name' => 'Alejandro']);
        $this->user('Cliente', ['name' => 'Persona A', 'hubspot_owner_id' => 'owner-a']);
        $this->user('Cliente', ['name' => 'Persona B', 'hubspot_owner_id' => 'owner-a']);
        $this->user('Cliente', ['name' => 'Sin responsable']);
        $this->user('Empleado', ['name' => 'Empleado', 'hubspot_owner_id' => 'owner-a']);
        $response = $this->actingAs($actor)->postJson(route('analytics.preview'), $this->definition([
            'mode' => 'summary', 'group_by' => 'owner_name', 'aggregate' => 'count', 'chart' => 'bar',
        ]))->assertOk()->assertJsonPath('total', 3)->assertHeader('Cache-Control', 'no-store, private');
        $rows = collect($response->json('rows'))->keyBy('group');
        $this->assertSame(2, $rows['Alejandro · #owner-a']['value']); $this->assertSame(1, $rows['Sin asignar']['value']);
    }

    public function test_numeric_aggregation_and_date_filters_have_correct_boundaries(): void
    {
        DB::table('negocios')->insert([
            ['name' => 'A', 'amount' => 100, 'currency' => 'EUR', 'created_at' => '2026-12-01 00:00:00'],
            ['name' => 'B', 'amount' => 50, 'currency' => 'EUR', 'created_at' => '2026-12-23 23:59:59'],
            ['name' => 'C', 'amount' => 900, 'currency' => 'EUR', 'created_at' => '2026-12-24 00:00:00'],
        ]);
        $this->actingAs($this->user('Administrador'))->postJson(route('analytics.preview'), [
            'module' => 'deals', 'mode' => 'summary', 'columns' => ['name'], 'group_by' => 'currency', 'aggregate' => 'sum', 'metric_field' => 'amount',
            'filters' => [['field' => 'created_at', 'operator' => 'between', 'value' => '2026-12-01,2026-12-23']],
        ])->assertOk()->assertJsonPath('total', 2)->assertJsonPath('rows.0.value', 150);
        $this->postJson(route('analytics.preview'), $this->definition(['filters' => [['field' => 'created_at', 'operator' => 'eq', 'value' => '2026-02-30']]]))->assertUnprocessable();
        $this->postJson(route('analytics.preview'), $this->definition(['mode' => 'summary', 'aggregate' => 'sum', 'metric_field' => 'name']))->assertUnprocessable();
    }

    public function test_saved_reports_and_dashboards_are_private_and_revalidated_on_execution(): void
    {
        $first = $this->user('Administrador'); $second = $this->user('Administrador');
        $report = $this->actingAs($first)->postJson(route('analytics.reports.store'), ['name' => 'Mi cartera', 'definition' => $this->definition()])->assertOk()->json();
        $dashboard = $this->postJson(route('analytics.dashboards.store'), ['name' => 'Mi panel'])->assertOk()->json();
        $url = route('analytics.dashboards.store').'/'.$dashboard['id'];
        $this->postJson($url.'/widgets', ['report_id' => $report['id']])->assertOk();
        $this->getJson($url)->assertOk()->assertJsonPath('widgets.0.report.name', 'Mi cartera');
        $this->actingAs($second)->getJson($url)->assertNotFound();
        $this->postJson($url.'/widgets', ['report_id' => $report['id']])->assertNotFound();
        $this->deleteJson(route('analytics.reports.store').'/'.$report['id'])->assertNotFound();
        $this->putJson(route('analytics.reports.store').'/'.$report['id'], ['name' => 'Robado', 'definition' => $this->definition()])->assertNotFound();
        $other = $this->postJson(route('analytics.dashboards.store'), ['name' => 'Otro panel'])->assertOk()->json();
        $this->postJson(route('analytics.dashboards.store').'/'.$other['id'].'/widgets', ['report_id' => $report['id']])->assertNotFound();
        DB::table('analytics_reports')->where('id', $report['id'])->update(['definition' => json_encode($this->definition(['columns' => ['password']]))]);
        $this->actingAs($first)->getJson($url)->assertOk()->assertJsonStructure(['widgets' => [['error']]]);
    }

    public function test_csv_exports_matching_rows_and_neutralizes_spreadsheet_formulas(): void
    {
        $this->user('Cliente', ['name' => '=HYPERLINK("https://example.test")']);
        $this->user('Cliente', ['name' => 'Otra persona']);
        $response = $this->actingAs($this->user('Administrador'))->post(route('analytics.export'), $this->definition([
            'columns' => ['name'], 'filters' => [['field' => 'name', 'operator' => 'contains', 'value' => 'HYPERLINK']],
        ]))->assertOk();
        $csv = $response->streamedContent();
        $this->assertStringContainsString("'=HYPERLINK", $csv); $this->assertStringNotContainsString('Otra persona', $csv);
    }

    public function test_preview_is_limited_but_csv_can_export_all_matching_rows(): void
    {
        $actor = $this->user('Administrador');
        $this->user('Cliente', ['name' => 'Representado']);
        for ($i = 0; $i < 205; $i++) DB::table('negocios')->insert(['name' => 'Negocio '.$i, 'amount' => $i, 'currency' => 'EUR']);
        $definition = ['module' => 'deals', 'columns' => ['name']];
        $this->actingAs($actor)->postJson(route('analytics.preview'), $definition)->assertOk()->assertJsonCount(200, 'rows')->assertJsonPath('truncated', true)->assertJsonPath('total', 205);
        $csv = $this->post(route('analytics.export'), $definition)->assertOk()->streamedContent();
        $this->assertCount(206, array_filter(explode("\n", $csv)));
    }

    public function test_custom_fields_are_typed_and_sensitive_definitions_cannot_be_exported(): void
    {
        Schema::create('custom_field_definitions', function (Blueprint $t) {
            $t->id(); $t->string('entity_type'); $t->string('key'); $t->string('label'); $t->string('data_type'); $t->boolean('is_active')->default(true);
        });
        Schema::create('custom_field_values', function (Blueprint $t) {
            $t->id(); $t->integer('entity_id'); $t->string('entity_type'); $t->integer('custom_field_definition_id'); $t->json('value'); $t->text('value_text')->nullable();
        });
        DB::table('custom_field_definitions')->insert([
            ['id' => 1, 'entity_type' => 'client', 'key' => 'score', 'label' => 'Puntuación', 'data_type' => 'number'],
            ['id' => 2, 'entity_type' => 'client', 'key' => 'api_token', 'label' => 'Secreto', 'data_type' => 'text'],
        ]);
        foreach ([2, 10, 100] as $score) {
            $client = $this->user('Cliente', ['name' => 'Persona '.$score]);
            DB::table('custom_field_values')->insert(['entity_id' => $client->id, 'entity_type' => 'client', 'custom_field_definition_id' => 1, 'value' => json_encode($score)]);
        }
        $this->actingAs($this->user('Administrador'));
        $fields = $this->getJson(route('analytics.catalog', 'clients'))->assertOk()->json('fields');
        $this->assertContains('custom_1', array_column($fields, 'key')); $this->assertNotContains('custom_2', array_column($fields, 'key'));
        foreach ([['gt', '5', 2], ['between', '5,20', 1], ['in', '2,100', 2]] as [$op, $value, $expected]) {
            $this->postJson(route('analytics.preview'), $this->definition(['columns' => ['name', 'custom_1'], 'filters' => [['field' => 'custom_1', 'operator' => $op, 'value' => $value]]]))
                ->assertOk()->assertJsonPath('total', $expected);
        }
        $this->postJson(route('analytics.preview'), $this->definition(['module' => 'custom_values', 'columns' => ['value_text']]))->assertUnprocessable();
    }

    public function test_screen_renders_and_can_produce_an_isolated_browser_preview(): void
    {
        $this->actingAs($this->user('Administrador'));
        DB::table('hubspot_owners')->insert([['id' => '1', 'name' => 'Alejandro Díaz'], ['id' => '2', 'name' => 'Asesor de ventas']]);
        $advisor = $this->user('Empleado', ['name' => 'Alejandro Díaz']); $second = $this->user('Empleado', ['name' => 'Asesor de ventas']);
        $this->user('Empleado', ['name' => 'Asesor sin asignaciones']);
        $this->user('Cliente', ['name' => 'Representado de prueba', 'hubspot_owner_id' => '1', 'owner_id' => $advisor->id]);
        $this->user('Cliente', ['name' => 'Representada de prueba', 'hubspot_owner_id' => '2', 'owner_id' => $second->id]);
        $html = $this->get(route('analytics.index'))->assertOk()->assertSee('Clientes por propietario')->assertSee('analytics-app')->getContent();
        if ($directory = getenv('SEFAR_ANALYTICS_PREVIEW_DIR')) {
            file_put_contents($directory.'/index.html', $html);
            file_put_contents($directory.'/catalog.json', json_encode(app(AnalyticsCatalog::class)->publicModule('clients')));
            $query = app(AnalyticsQuery::class);
            file_put_contents($directory.'/result.json', json_encode($query->result($query->validate($this->definition(['mode' => 'summary', 'group_by' => 'owner_name', 'aggregate' => 'count', 'chart' => 'bar'])))));
            file_put_contents($directory.'/portfolio-catalog.json', json_encode(app(AnalyticsCatalog::class)->publicModule('owner_portfolio')));
            file_put_contents($directory.'/portfolio-result.json', json_encode($query->result($query->validate(['module' => 'owner_portfolio', 'mode' => 'summary', 'group_by' => 'owner_name', 'aggregate' => 'sum', 'metric_field' => 'client_count', 'chart' => 'bar']))));
        }
    }

    public function test_owner_summary_prefers_local_assignment_and_separates_people_with_identical_names(): void
    {
        $one = $this->user('Empleado', ['name' => 'Asesor']); $two = $this->user('Empleado', ['name' => 'Asesor']);
        $this->user('Cliente', ['name' => 'Persona A', 'owner_id' => $one->id]);
        $this->user('Cliente', ['name' => 'Persona B', 'owner_id' => $two->id]);
        $rows = $this->actingAs($this->user('Administrador'))->postJson(route('analytics.preview'), $this->definition([
            'mode' => 'summary', 'group_by' => 'owner_name', 'aggregate' => 'count',
        ]))->assertOk()->assertJsonCount(2, 'rows')->json('rows');
        $this->assertNotSame($rows[0]['group'], $rows[1]['group']);
        $this->assertSame(1, $rows[0]['value']); $this->assertSame(1, $rows[1]['value']);
    }

    public function test_opaque_provider_diagnostics_are_not_reportable(): void
    {
        Schema::create('monday_service_registrations', function (Blueprint $t) { $t->id(); $t->string('status'); $t->text('last_error'); });
        DB::table('monday_service_registrations')->insert(['status' => 'failed', 'last_error' => '{"errors":"private-diagnostic-sentinel"}']);
        $this->actingAs($this->user('Administrador'));
        $keys = array_column($this->getJson(route('analytics.catalog', 'monday_registrations'))->assertOk()->json('fields'), 'key');
        $this->assertNotContains('last_error', $keys);
        $this->postJson(route('analytics.preview'), ['module' => 'monday_registrations', 'columns' => ['last_error']])->assertUnprocessable()->assertDontSee('private-diagnostic-sentinel');
        $this->postJson(route('analytics.export'), ['module' => 'monday_registrations', 'columns' => ['last_error']])->assertUnprocessable();
    }

    public function test_global_indicator_is_not_the_sum_of_group_averages(): void
    {
        DB::table('negocios')->insert([
            ['name' => 'A', 'amount' => 100, 'currency' => 'EUR'], ['name' => 'B', 'amount' => 200, 'currency' => 'USD'],
            ['name' => 'C', 'amount' => 300, 'currency' => 'USD'],
        ]);
        $response = $this->actingAs($this->user('Administrador'))->postJson(route('analytics.preview'), [
            'module' => 'deals', 'mode' => 'summary', 'group_by' => 'currency', 'aggregate' => 'avg', 'metric_field' => 'amount', 'chart' => 'number',
        ])->assertOk();
        $this->assertSame(200.0, (float) $response->json('metric_value'));
    }

    public function test_portfolio_includes_users_with_zero_clients_without_exposing_internal_profile_fields(): void
    {
        $assigned = $this->user('Empleado', ['name' => 'Con cartera']); $empty = $this->user('Empleado', ['name' => 'Sin cartera']);
        $this->user('Cliente', ['owner_id' => $assigned->id]);
        $this->actingAs($this->user('Administrador'));
        $response = $this->postJson(route('analytics.preview'), ['module' => 'owner_portfolio', 'columns' => ['id', 'name', 'client_count']])->assertOk();
        $rows = collect($response->json('rows'))->keyBy('id');
        $this->assertSame(1, $rows[$assigned->id]['client_count']); $this->assertSame(0, $rows[$empty->id]['client_count']);
        $this->postJson(route('analytics.preview'), ['module' => 'owner_portfolio', 'columns' => ['is_superadmin']])->assertUnprocessable();
        $this->postJson(route('analytics.preview'), ['module' => 'owner_portfolio', 'mode' => 'summary', 'group_by' => 'owner_name', 'aggregate' => 'sum', 'metric_field' => 'client_count'])
            ->assertOk()->assertJsonPath('metric_value', 1);
    }
}
