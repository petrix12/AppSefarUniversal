<?php

namespace Tests\Feature;

use App\Models\Cos;
use App\Models\CosFase;
use App\Models\CosStatusEmailTemplate;
use App\Models\User;
use App\Services\CosStatusEmailTemplates;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class CosStatusEmailTemplatesTest extends TestCase
{
    use \Tests\Concerns\RegistrationSchema;

    protected function setUp(): void
    {
        parent::setUp();
        config(['cache.default'=>'array','session.driver'=>'array','services.openrouter.key'=>'test-key']);
        Http::preventStrayRequests();
        $this->createRegistrationSchema();
        $this->artisan('migrate', ['--path'=>[
            'database/migrations/2025_12_10_093736_create_cos_table.php',
            'database/migrations/2025_12_10_093825_create_cos_fases_table.php',
            'database/migrations/2025_12_10_094020_create_cos_pasos_table.php',
            'database/migrations/2025_12_10_094047_create_cos_subfases_table.php',
            'database/migrations/2025_12_14_223652_add_orden_to_cos_fases_table.php',
            'database/migrations/2025_12_14_220106_add_orden_to_cos_subfases_table.php',
            'database/migrations/2026_12_02_150100_create_cos_status_email_templates_table.php',
            'database/migrations/2026_05_07_100000_create_settings_table.php',
            'database/migrations/2026_10_09_120000_create_ai_process_settings_table.php',
        ]])->assertExitCode(0);
    }

    private function admin(): User
    {
        \Spatie\Permission\Models\Role::findOrCreate('Administrador');
        \Spatie\Permission\Models\Permission::findOrCreate('administrador');
        return tap(User::factory()->create(), function ($user) { $user->syncRoles(['Administrador']); $user->givePermissionTo('administrador'); });
    }

    public function test_admin_can_save_and_only_internal_admin_can_manage_templates(): void
    {
        $cos = Cos::create(['nombre'=>'Proceso Europa']);
        $this->actingAs($this->admin())->post(route('cos-notifications.templates.store'), [
            'scope_key'=>'cos:'.$cos->id, 'subject'=>'Estatus {{status_name}}',
            'body_html'=>'<p>Hola {{first_name}}</p><script>alert(1)</script>', 'enabled'=>'1',
        ])->assertSessionHasNoErrors();
        $this->assertDatabaseHas('cos_status_email_templates', ['scope_key'=>'cos:'.$cos->id]);
        $this->assertDatabaseMissing('cos_status_email_templates', ['body_html'=>'<p>Hola {{first_name}}</p><script>alert(1)</script>']);
        $this->actingAs(User::factory()->create())->get(route('cos-notifications.templates.index'))->assertForbidden();
        \Spatie\Permission\Models\Role::findOrCreate('Cliente');
        $client = User::factory()->create();
        $client->assignRole('Cliente');
        $client->givePermissionTo('administrador');
        $this->actingAs($client)->get(route('cos-notifications.templates.index'))->assertForbidden();
        $this->assertSame(1, CosStatusEmailTemplate::count());
    }

    public function test_admin_view_loads_the_shared_drag_editor_and_sandboxed_preview(): void
    {
        $this->actingAs($this->admin())->get(route('cos-notifications.templates.index'))->assertOk()
            ->assertSee('template-builder-canvas')->assertSee('template-builder-preview-frame')
            ->assertSee('marketing-template-builder.css')->assertSee('sandbox')
            ->assertSee('cos-ai-generate')->assertSee('scope_key');
    }

    public function test_template_scope_must_resolve_and_cannot_cross_a_nonexistent_parent(): void
    {
        $this->actingAs($this->admin())->post(route('cos-notifications.templates.store'), [
            'scope_key'=>'phase:99999','subject'=>'Test','body_html'=>'<p>Test</p>','enabled'=>'1',
        ])->assertSessionHasErrors('scope_key');
        $this->assertSame(0, CosStatusEmailTemplate::count());
    }

    public function test_editing_scope_moves_the_same_template_and_rejects_duplicate_destination(): void
    {
        $cos=Cos::create(['nombre'=>'Europa']);
        $template=CosStatusEmailTemplate::create(['scope_key'=>'default','subject'=>'Original','body_html'=>'<p>Body</p>','enabled'=>true]);
        $this->actingAs($this->admin())->put(route('cos-notifications.templates.update',$template), [
            'scope_key'=>'cos:'.$cos->id,'subject'=>'Movida','body_html'=>'<p>Body</p>','enabled'=>'1',
        ])->assertRedirect(route('cos-notifications.templates.edit',$template));
        $this->assertSame(1,CosStatusEmailTemplate::count());
        $this->assertDatabaseHas('cos_status_email_templates',['id'=>$template->id,'scope_key'=>'cos:'.$cos->id]);
        $existing=CosStatusEmailTemplate::create(['scope_key'=>'default','subject'=>'Otra','body_html'=>'<p>Otro</p>','enabled'=>true]);
        $this->actingAs($this->admin())->put(route('cos-notifications.templates.update',$template->fresh()), [
            'scope_key'=>'default','subject'=>'Colisión','body_html'=>'<p>Body</p>','enabled'=>'1',
        ])->assertSessionHasErrors('scope_key');
        $this->assertDatabaseHas('cos_status_email_templates',['id'=>$template->id,'scope_key'=>'cos:'.$cos->id]);
        $this->assertDatabaseHas('cos_status_email_templates',['id'=>$existing->id,'scope_key'=>'default']);
    }

    public function test_render_uses_most_specific_enabled_template_then_default_and_escapes_values(): void
    {
        $cos=Cos::create(['nombre'=>'Europa']); $phase=CosFase::create(['cos_id'=>$cos->id,'numero'=>1,'titulo'=>'Revisión']);
        CosStatusEmailTemplate::create(['scope_key'=>'default','subject'=>'Default','body_html'=>'<p>{{status_name}}</p>','enabled'=>true]);
        CosStatusEmailTemplate::create(['scope_key'=>'cos:'.$cos->id,'cos_id'=>$cos->id,'subject'=>'{{status_name}}','body_html'=>'<p>{{status_name}}</p>','enabled'=>true]);
        CosStatusEmailTemplate::create(['scope_key'=>'phase:'.$phase->id,'cos_id'=>$cos->id,'fase_id'=>$phase->id,'subject'=>'Cambio: {{status_name}}','body_html'=>'<p>{{first_name}} · {{previous_status}}</p><a href={{status_name}}>Ir</a>','enabled'=>true]);
        $user=User::factory()->create(['name'=>'<img src=x onerror=1>']);
        $result=app(CosStatusEmailTemplates::class)->render($user,['cos_id'=>$cos->id,'fase_id'=>$phase->id,'status_name'=>'Nuevo <script>','process_name'=>'Europa','phase_name'=>'Revisión'],['status_name'=>'Anterior']);
        $this->assertSame('Cambio: Nuevo <script>',$result['subject']);
        $this->assertStringNotContainsString('<img',$result['html']);
        $this->assertStringNotContainsString('<script>',$result['html']);
        $this->assertStringNotContainsString('href="Nuevo <script>"',$result['html']);
        $this->assertSame('phase:'.$phase->id, CosStatusEmailTemplate::find($result['template_id'])->scope_key);
    }

    public function test_inactive_specific_template_falls_back_to_default_and_missing_template_has_safe_default(): void
    {
        $cos=Cos::create(['nombre'=>'Europa']);
        CosStatusEmailTemplate::create(['scope_key'=>'default','subject'=>'Base','body_html'=>'<p>{{process_name}}</p>','enabled'=>true]);
        CosStatusEmailTemplate::create(['scope_key'=>'cos:'.$cos->id,'cos_id'=>$cos->id,'subject'=>'Off','body_html'=>'Off','enabled'=>false]);
        $user=User::factory()->create();
        $result=app(CosStatusEmailTemplates::class)->render($user,['cos_id'=>$cos->id,'process_name'=>'Europa'],null);
        $this->assertSame('Base',$result['subject']);
        CosStatusEmailTemplate::query()->delete();
        $this->assertNull(app(CosStatusEmailTemplates::class)->render($user,['status_name'=>'En curso'],null)['template_id']);
    }

    public function test_supported_link_variables_work_with_single_quotes_and_unquoted_attributes(): void
    {
        CosStatusEmailTemplate::create([
            'scope_key' => 'default', 'subject' => 'Novedad', 'enabled' => true,
            'body_html' => "<a href='{{cos_url}}'>Mi expediente</a><a href={{cos_url}}>Ver proceso</a>",
        ]);
        $result = app(CosStatusEmailTemplates::class)->render(User::factory()->create(), [], null);
        $this->assertSame(2, substr_count($result['html'], 'href="'.route('clientes.status').'"'));
    }

    public function test_ai_includes_only_selected_uploaded_images_and_ignores_external_image_urls(): void
    {
        config(['filesystems.disks.s3.url'=>null,'filesystems.disks.s3.bucket'=>'assets','filesystems.disks.s3.region'=>'us-east-1']);
        Storage::fake('s3');
        $path='marketing/templates/2026/12/11111111-1111-4111-8111-111111111111.png';
        Storage::disk('s3')->put($path,'image-bytes');
        $selected='https://assets.s3.us-east-1.amazonaws.com/'.$path;
        Http::fake(['openrouter.ai/*'=>Http::response(['choices'=>[['message'=>['content'=>json_encode([
            'name'=>'Estatus','subject'=>'Actualización','preheader'=>'Novedad','headline'=>'Tu proceso',
            'paragraphs'=>['Actualizamos tu proceso.'],'highlight'=>null,'points'=>[],
            'button_label'=>'Consultar','closing'=>'Equipo Sefar','url'=>'https://model-image.example/image.png',
        ])]]]])]);
        $this->actingAs($this->admin())->postJson(route('cos-notifications.templates.generate'),[
            'brief'=>'Informar el estatus.','scope_key'=>'default','context'=>['process_name'=>'PII que no debe enviarse'],
            'image_urls'=>[$selected,'https://untrusted.example/not-selected.png'],
        ])->assertOk()->assertJson(fn($json)=>$json->where('name','Estatus')->where('body_html',fn($html)=>str_contains($html,$selected)&&!str_contains($html,'untrusted.example')&&!str_contains($html,'model-image.example'))->etc());
        Http::assertSent(fn($request)=>str_contains($request['messages'][1]['content'],'Informar el estatus.')&&!str_contains($request['messages'][1]['content'],'PII que no debe enviarse'));
    }
}
