<?php

namespace Tests\Feature;

use App\Models\Form001Submission;
use App\Services\NativeForm001SchemaService;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\DB;
use App\Http\Middleware\AuditRequests;
use Illuminate\Support\Facades\Validator;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Spatie\Permission\Models\Role;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

class NativeForm001Test extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:', 'cache.default' => 'array']);
        DB::purge('sqlite');
        Http::preventStrayRequests();
        $this->withoutMiddleware(AuditRequests::class);
        $this->artisan('migrate', ['--path' => [
            'database/migrations/2014_10_12_000000_create_users_table.php',
            'database/migrations/2021_03_08_173429_create_permission_tables.php',
            'database/migrations/2026_12_10_180000_create_form001_submissions_table.php',
        ]])->assertExitCode(0);
        $clientRole = Role::findOrCreate('Cliente', 'web');
        $adminRole = Role::findOrCreate('Administrador', 'web');
        $clientRole->givePermissionTo(Permission::findOrCreate('cliente', 'web'));
        $adminRole->givePermissionTo(Permission::findOrCreate('administrador', 'web'));
    }



    public function test_http_submission_auth_schema_version_email_idempotency_and_onboarding_isolation(): void
    {
        $client = $this->makeUser();
        $client->assignRole('Cliente');
        $form = $this->nativeFormFixture();
        $this->bindNativeForm($form);
        $this->actingAs($client);
        $show = $this->get(route('clientes.form001-native'));
        $show->assertOk()->assertSee('data-role-ai-private', false)->assertSee('name="schema_hash"', false);

        $key = 'c02fb55c-7d9e-4d5c-88b6-9971ee365e26';
        $base = ['form_id' => $form['form_id'], 'schema_hash' => $form['schema_hash'], 'idempotency_key' => $key];
        $this->from(route('clientes.form001-native'))->post(route('clientes.form001-native.store'), array_replace($base, ['form_id' => 'ffffffff-ffff-ffff-ffff-ffffffffffff']))
            ->assertNotFound();
        $this->from(route('clientes.form001-native'))->post(route('clientes.form001-native.store'), $base + [
            'responses' => ['city' => 'Caracas', 'genero' => 'FEMENINO / FEMALE', 'email' => 'forged@example.test'],
            'uploads' => ['pasaporte__documento_' => UploadedFile::fake()->create('pasaporte.pdf', 1, 'application/pdf')],
        ])->assertRedirect()->assertSessionHasErrors();

        $contents = '%PDF-1.4 test';
        $payload = fn (string $city) => $base + [
            'responses' => ['city' => $city, 'genero' => 'FEMENINO / FEMALE'],
            'uploads' => ['pasaporte__documento_' => UploadedFile::fake()->createWithContent('pasaporte.pdf', $contents)],
        ];
        $pay = $client->pay;
        $roles = $client->getRoleNames()->all();
        $permissions = $client->getAllPermissions()->modelKeys();
        $this->from(route('clientes.form001-native'))->post(route('clientes.form001-native.store'), $payload('Caracas'))
            ->assertRedirect(route('clientes.form001-native', ['form_id' => $form['form_id']]))
            ->assertSessionHasNoErrors();
        $submission = Form001Submission::where('user_id', $client->id)->firstOrFail();
        $this->assertSame('Caracas', $submission->responses['city']);
        Storage::disk('local')->assertExists($submission->files['pasaporte__documento_']['path']);
        $this->assertSame($pay, $client->fresh()->pay);
        $this->assertSame($roles, $client->fresh()->getRoleNames()->all());
        $this->assertSame($permissions, $client->fresh()->getAllPermissions()->modelKeys());

        $this->from(route('clientes.form001-native'))->post(route('clientes.form001-native.store'), $payload('Caracas'))
            ->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame(1, Form001Submission::where('user_id', $client->id)->count());
        $this->from(route('clientes.form001-native'))->post(route('clientes.form001-native.store'), $payload('Maracaibo'))
            ->assertStatus(409);
        $this->from(route('clientes.form001-native'))->post(route('clientes.form001-native.store'), array_replace($base, [
            'schema_hash' => str_repeat('0', 64),
            'responses' => ['city' => 'Caracas', 'genero' => 'FEMENINO / FEMALE'],
            'uploads' => ['pasaporte__documento_' => UploadedFile::fake()->createWithContent('pasaporte.pdf', $contents)],
        ]))->assertStatus(409);
        $this->assertSame(1, Form001Submission::where('user_id', $client->id)->count());

        $otherClient = $this->makeUser();
        $otherClient->assignRole('Cliente');
        $this->actingAs($otherClient)->get(route('clientes.form001-native.file', ['submission' => $submission->id, 'field' => 'pasaporte__documento_']))
            ->assertForbidden();
        $ownerDownload = $this->actingAs($client)->get(route('clientes.form001-native.file', ['submission' => $submission->id, 'field' => 'pasaporte__documento_']));
        $ownerDownload->assertOk();
        $this->assertStringContainsString('no-store', (string) $ownerDownload->headers->get('Cache-Control'));

        $admin = $this->makeUser();
        $admin->assignRole('Administrador');
        $this->actingAs($otherClient)->get(route('admin.form001-native.review', ['user' => $client->id]))->assertForbidden();
        $this->actingAs($admin)->get(route('admin.form001-native.review', ['user' => $client->id]))
            ->assertOk()->assertSee('data-role-ai-private');
        $this->actingAs($admin)->get(route('clientes.form001-native.file', ['submission' => $submission->id, 'field' => 'pasaporte__documento_']))->assertOk();
    }

    private function nativeFormFixture(): array
    {
        $schemaService = app(NativeForm001SchemaService::class);
        $formId = 'ae73e323-14a8-40f4-a20c-4a33a30aabde';
        $schema = $schemaService->schema($formId);
        $allFields = $schemaService->fields($schema);
        $fields = array_intersect_key($allFields, array_flip(['city', 'genero', 'pasaporte__documento_']));
        return [
            'form_id' => $formId,
            'title' => 'Formulario 001 de prueba',
            'service' => 'Servicio de prueba',
            'schema' => $schema,
            'schema_hash' => hash('sha256', json_encode($schema, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)),
            'fields' => $fields,
        ];
    }

    private function bindNativeForm(array $form): void
    {
        $mock = \Mockery::mock(NativeForm001SchemaService::class)->makePartial();
        $mock->shouldReceive('formsFor')->zeroOrMoreTimes()->andReturn([$form]);
        $this->app->instance(NativeForm001SchemaService::class, $mock);
    }

    public function test_public_schema_is_versioned_and_has_real_required_fields_and_choices(): void
    {
        $schemas = app(NativeForm001SchemaService::class);
        $schema = $schemas->schema('ae73e323-14a8-40f4-a20c-4a33a30aabde');
        $fields = $schemas->fields($schema);
        $this->assertArrayHasKey('city', $fields);
        $this->assertTrue($fields['city']['required']);
        $this->assertContains('FEMENINO / FEMALE', array_column($fields['genero']['options'], 'value'));
        $this->assertNotEmpty($schemas->schema('ae73e323-14a8-40f4-a20c-4a33a30aabde')['guid']);
    }

    public function test_schema_validation_requires_fields_and_rejects_unknown_or_invalid_choices(): void
    {
        $schemas = app(NativeForm001SchemaService::class);
        $schema = $schemas->schema('ae73e323-14a8-40f4-a20c-4a33a30aabde');
        $fields = $schemas->fields($schema);
        try {
            $schemas->validateValues(['genero' => $fields['genero']], ['genero' => 'inventado'], []);
            $this->fail('Expected schema validation failure.');
        } catch (\RuntimeException $exception) {
            $this->assertStringContainsString('opción válida', $exception->getMessage());
        }
        try {
            $schemas->validateValues($fields, ['email' => 'victim@example.test'], []);
            $this->fail('Expected hidden email rejection.');
        } catch (\RuntimeException $exception) {
            $this->assertStringContainsString('no permitido', $exception->getMessage());
        }
    }

    public function test_dependent_required_fields_only_apply_when_their_parent_condition_is_visible(): void
    {
        $schemas = app(NativeForm001SchemaService::class);
        $schema = $schemas->schema('eafda353-6a99-419d-aa6e-221e2c880a46');
        $fields = $schemas->fields($schema);
        $visible = $schemas->visibleFields($fields, ['tiene_hijos' => 'No']);
        $this->assertArrayNotHasKey('cuantos_hijos_tiene_', $visible);
        $visible = $schemas->visibleFields($fields, ['tiene_hijos' => 'Si']);
        $this->assertArrayHasKey('cuantos_hijos_tiene_', $visible);
    }

    public function test_profile_bound_hidden_service_enables_its_questions_without_accepting_a_posted_override(): void
    {
        $schemas=app(NativeForm001SchemaService::class);
        $fields=$schemas->fields($schemas->schema('ae73e323-14a8-40f4-a20c-4a33a30aabde'));
        $visible=$schemas->visibleFields($fields,[],['nacionalidad_solicitada'=>'Española LMD']);
        $this->assertArrayHasKey('tengo_certeza_de_mi_antepasado_espanol_',$visible);
        $this->assertArrayHasKey('vinculo_antepasados',$visible);
        $this->assertArrayNotHasKey('nacionalidad_solicitada',$visible);
        $this->assertArrayNotHasKey('tengo_certeza_de_mi_antepasado_espanol_',$schemas->visibleFields($fields,[],['nacionalidad_solicitada'=>'Italiana']));
        $this->expectException(\RuntimeException::class);
        $schemas->validateValues($fields,['nacionalidad_solicitada'=>'Italiana'],[],['nacionalidad_solicitada'=>'Española LMD']);
    }

    public function test_conditional_required_fields_are_checked_only_when_the_parent_matches(): void
    {
        $schemas = app(NativeForm001SchemaService::class);
        $allFields = $schemas->fields($schemas->schema('eafda353-6a99-419d-aa6e-221e2c880a46'));
        $parent = 'su_conyugue_perdio_renuncio_o_recupero_en_algun_momento_la_nacionalidad_espanola';
        $child = $allFields[$parent]['dependentFieldFilters'][0]['dependentFormField']['name'];
        $fields = [$parent => $allFields[$parent], $child => $allFields[$child]];
        $this->assertSame([$parent => 'No'], $schemas->validateValues($fields, [$parent => 'No'], []));
        try {
            $schemas->validateValues($fields, [$parent => 'Sí'], []);
            $this->fail('The dependent required answer should be required when shown.');
        } catch (\RuntimeException $exception) {
            $this->assertStringContainsString('Completa:', $exception->getMessage());
        }
    }

    public function test_file_field_is_required_and_upload_rules_reject_unsupported_types(): void
    {
        $schemas = app(NativeForm001SchemaService::class);
        $fields = $schemas->fields($schemas->schema('ae73e323-14a8-40f4-a20c-4a33a30aabde'));
        try {
            $schemas->validateValues(['pasaporte__documento_' => $fields['pasaporte__documento_']], [], []);
            $this->fail('The required passport file should be required.');
        } catch (\RuntimeException $exception) {
            $this->assertStringContainsString('adjuntar', $exception->getMessage());
        }
        $request = new \App\Http\Requests\NativeForm001Request;
        $validator = Validator::make(['uploads' => ['documento' => UploadedFile::fake()->create('documento.exe', 1, 'application/octet-stream')]], $request->rules());
        $this->assertTrue($validator->fails());
    }

    public function test_download_is_private_to_owner_or_internal_administrator(): void
    {
        $owner = $this->makeUser();
        $otherClient = $this->makeUser();
        $owner->assignRole('Cliente');
        $otherClient->assignRole('Cliente');
        Storage::fake('local');
        Storage::disk('local')->put('form001/'.$owner->id.'/passport.pdf', 'private');
        $submission = Form001Submission::create([
            'user_id' => $owner->id, 'form_id' => 'ae73e323-14a8-40f4-a20c-4a33a30aabde',
            'schema_hash' => str_repeat('a', 64), 'schema_snapshot' => ['guid' => 'ae73e323-14a8-40f4-a20c-4a33a30aabde'],
            'payload_hash' => str_repeat('b', 64), 'idempotency_key' => 'c02fb55c-7d9e-4d5c-88b6-9971ee365e26',
            'responses' => [], 'files' => ['pasaporte__documento_' => ['path' => 'form001/'.$owner->id.'/passport.pdf', 'name' => 'passport.pdf']],
            'status' => 'received_pending_validation',
        ]);
        $request = Request::create('/private-download');
        $request->setUserResolver(fn () => $otherClient);
        try {
            app(\App\Http\Controllers\NativeForm001Controller::class)->download($request, $submission->id, 'pasaporte__documento_');
            $this->fail('A different client must not download the file.');
        } catch (HttpException $exception) {
            $this->assertSame(403, $exception->getStatusCode());
        }
        $request->setUserResolver(fn () => $owner);
        $response = app(\App\Http\Controllers\NativeForm001Controller::class)->download($request, $submission->id, 'pasaporte__documento_');
        $this->assertSame(200, $response->getStatusCode());
        $this->assertStringContainsString('no-store', $response->headers->get('Cache-Control'));
    }

    private function makeUser(): \App\Models\User
    {
        $attributes = \App\Models\User::factory()->make()->getAttributes();
        $id = \Illuminate\Support\Facades\DB::table('users')->insertGetId($attributes);
        return \App\Models\User::findOrFail($id);
    }

    public function test_submission_ciphertext_and_idempotency_are_scoped_to_user(): void
    {
        $user = $this->makeUser();
        $submission = Form001Submission::create([
            'user_id' => $user->id,
            'form_id' => 'ae73e323-14a8-40f4-a20c-4a33a30aabde',
            'schema_hash' => str_repeat('a', 64),
            'schema_snapshot' => ['guid' => 'ae73e323-14a8-40f4-a20c-4a33a30aabde'],
            'payload_hash' => str_repeat('b', 64),
            'idempotency_key' => 'c02fb55c-7d9e-4d5c-88b6-9971ee365e26',
            'responses' => ['city' => 'Caracas', 'email' => 'sensitive@example.test'],
            'files' => ['passport' => ['path' => 'form001/private.pdf', 'name' => 'passport.pdf']],
            'status' => 'received_pending_validation',
        ]);
        $row = \Illuminate\Support\Facades\DB::table('form001_submissions')->where('id', $submission->id)->first();
        $this->assertStringNotContainsString('Caracas', $row->responses);
        $this->assertStringNotContainsString('sensitive@example.test', $row->responses);
        $this->assertStringNotContainsString('ae73e323', $row->schema_snapshot);
        $this->assertStringNotContainsString('passport.pdf', $row->files);
        $this->assertSame('Caracas', $submission->fresh()->responses['city']);
        $this->assertSame('form001/private.pdf', $submission->fresh()->files['passport']['path']);
        $this->expectException(QueryException::class);
        Form001Submission::create([
            'user_id' => $user->id,
            'form_id' => 'ae73e323-14a8-40f4-a20c-4a33a30aabde',
            'schema_hash' => str_repeat('a', 64),
            'schema_snapshot' => ['guid' => 'ae73e323-14a8-40f4-a20c-4a33a30aabde'],
            'payload_hash' => str_repeat('b', 64),
            'idempotency_key' => 'c02fb55c-7d9e-4d5c-88b6-9971ee365e26',
            'responses' => [], 'files' => [], 'status' => 'received_pending_validation',
        ]);
    }
}
