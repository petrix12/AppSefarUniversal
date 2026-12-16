<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\NavigationLayout;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\{DB, Http, Mail, Route, Schema};
use Spatie\Permission\Models\{Permission, Role};
use Tests\TestCase;

class NavigationLayoutTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['database.default'=>'sqlite','database.connections.sqlite.database'=>':memory:','cache.default'=>'array','session.driver'=>'array',
            'app.key'=>'base64:'.base64_encode(str_repeat('n',32))]);
        DB::purge('sqlite'); Http::preventStrayRequests(); Mail::fake();
        Schema::create('users', function (Blueprint $t): void {
            $t->id(); $t->string('name'); $t->string('email'); $t->string('password')->nullable(); $t->boolean('is_superadmin')->default(false); $t->timestamps();
        });
        require_once database_path('migrations/2021_03_08_173429_create_permission_tables.php');
        (new \CreatePermissionTables)->up();
        Schema::create('settings', function (Blueprint $t): void { $t->id(); $t->string('key')->unique(); $t->text('value')->nullable(); $t->timestamps(); });
        foreach (['administrador','parent-only','child-only'] as $ability) Permission::findOrCreate($ability);
        Role::findOrCreate('Cliente'); Role::findOrCreate('Empleado'); Role::findOrCreate('Administrador')->givePermissionTo('administrador');
        config(['adminlte.menu'=>[
            ['type'=>'sidebar-menu-search','text'=>'Buscar'],
            ['key'=>'restricted','text'=>'Original category','can'=>'parent-only','submenu'=>[
                ['text'=>'Secret screen','route'=>'automations.index','can'=>'child-only'],
            ]],
            ['key'=>'open','text'=>'Open category','submenu'=>[
                ['text'=>'Menu editor','route'=>'admin.navigation.index','can'=>'administrador'],
            ]],
            ['text'=>'Client portal','can'=>'cliente','submenu'=>[['text'=>'My file','url'=>'status']]],
        ]]);
    }

    private function actor(string $role='Administrador',array $abilities=[],bool $superadmin=false): User
    {
        $id=DB::table('users')->insertGetId(['name'=>$role,'email'=>uniqid().'@example.test']);
        $user=User::findOrFail($id);$user->forceFill(['is_superadmin'=>$superadmin])->save();$user->assignRole($role);$user->givePermissionTo($abilities);return $user;
    }
    private function payload(NavigationLayout $layout,bool $includeHidden=false): array
    {
        $fields=['id','text','parent','position','roles'];if($includeHidden)$fields[]='hidden';
        return array_values(array_map(fn ($node)=>array_intersect_key($node,array_flip($fields)),$layout->effective()));
    }
    private function destinations(array $menu): array
    {
        $result=[];foreach($menu as $item){if(isset($item['route']))$result[]=$item['route'];if(isset($item['submenu']))$result=[...$result,...$this->destinations($item['submenu'])];}return $result;
    }
    public function test_only_internal_admin_can_edit_and_routes_cannot_be_submitted(): void
    {
        $this->get(route('admin.navigation.index'))->assertRedirect();
        $this->actingAs($this->actor('Empleado'))->get(route('admin.navigation.index'))->assertForbidden();
        $this->actingAs($this->actor('Cliente',['administrador']))->get(route('admin.navigation.index'))->assertForbidden();
        $this->actingAs($this->actor())->get(route('admin.navigation.index'))->assertOk()->assertSee('navigation-editor');
        $items=$this->payload(app(NavigationLayout::class));$items[0]['route']='forged.route';
        $this->putJson(route('admin.navigation.update'),['revision'=>0,'items'=>$items])->assertUnprocessable();
        $this->assertSame(0,DB::table('settings')->count());
    }

    public function test_menu_can_be_saved_with_a_form_encoded_method_override(): void
    {
        $items=$this->payload(app(NavigationLayout::class));
        foreach($items as &$item) if($item['text']==='Secret screen') $item['text']='Nombre actualizado'; unset($item);
        $this->actingAs($this->actor())->post(route('admin.navigation.update'),[
            '_method'=>'PUT','revision'=>0,'items_json'=>json_encode($items,JSON_UNESCAPED_UNICODE),
        ],['Accept'=>'application/json'])->assertOk()->assertJsonPath('revision',1);
        $this->assertStringContainsString('Nombre actualizado',json_encode(app(NavigationLayout::class)->stored()));
        $this->post(route('admin.navigation.update'),['_method'=>'PUT','revision'=>1,'items_json'=>'{invalid'],['Accept'=>'application/json'])
            ->assertUnprocessable()->assertJsonValidationErrors('items');
    }
    public function test_moving_and_renaming_preserves_routes_and_original_ancestor_permissions(): void
    {
        $layout=app(NavigationLayout::class);$items=$this->payload($layout);
        foreach($items as &$item)if($item['text']==='Secret screen'){$item['parent']='group:open';$item['text']='Renamed screen';}unset($item);
        $this->actingAs($this->actor())->putJson(route('admin.navigation.update'),['revision'=>0,'items'=>$items])->assertOk()->assertJsonPath('revision',1);
        $withoutParent=$this->actor('Empleado',['child-only']);
        $this->assertNotContains('automations.index',$this->destinations($layout->menu($withoutParent)));
        $withBoth=$this->actor('Empleado',['child-only','parent-only']);
        $this->assertContains('automations.index',$this->destinations($layout->menu($withBoth)));
        $this->actingAs($withBoth);
        app()->forgetInstance(\JeroenNoten\LaravelAdminLte\AdminLte::class);
        $adminlte = app(\JeroenNoten\LaravelAdminLte\AdminLte::class);
        $this->assertInstanceOf(\App\Support\SefarAdminLte::class, $adminlte);
        $this->assertStringContainsString('Renamed screen', json_encode($adminlte->menu('sidebar')));
        $this->assertStringContainsString('Renamed screen',json_encode($layout->menu($withBoth)));
        $this->assertSame(config('adminlte.menu'),$layout->menu($this->actor('Cliente')));
        $this->actingAs($this->actor())->putJson(route('admin.navigation.update'),['revision'=>0,'items'=>$items])->assertUnprocessable()->assertJsonValidationErrors('revision');
    }
    public function test_menu_role_selection_restricts_visibility_without_granting_route_permissions(): void
    {
        $auditor = Role::findOrCreate('Auditor');
        $layout = app(NavigationLayout::class);
        $items = $this->payload($layout);
        foreach ($items as &$item) if ($item['text'] === 'Secret screen') $item['roles'] = [$auditor->id];
        unset($item);
        $this->actingAs($this->actor())->putJson(route('admin.navigation.update'), ['revision'=>0,'items'=>$items])->assertOk();
        $employee = $this->actor('Empleado', ['parent-only','child-only']);
        $this->assertNotContains('automations.index', $this->destinations($layout->menu($employee)));
        $employee->assignRole('Auditor'); $employee->unsetRelation('roles');
        $this->assertContains('automations.index', $this->destinations($layout->menu($employee)));
        $auditorWithoutPermissions = $this->actor('Auditor');
        $this->assertNotContains('automations.index', $this->destinations($layout->menu($auditorWithoutPermissions)));
        $items = $this->payload($layout);
        foreach ($items as &$item) if ($item['text'] === 'Secret screen') $item['roles'] = [];
        unset($item);
        $this->actingAs($this->actor())->putJson(route('admin.navigation.update'), ['revision'=>1,'items'=>$items])->assertOk();
        $this->assertNotContains('automations.index', $this->destinations($layout->menu($employee)));
    }

    public function test_parent_role_visibility_applies_and_unknown_or_foreign_guard_roles_are_rejected(): void
    {
        $employeeRole = Role::findByName('Empleado');
        $layout = app(NavigationLayout::class);
        $items = $this->payload($layout);
        foreach ($items as &$item) if ($item['id'] === 'group:restricted') $item['roles'] = [$employeeRole->id];
        unset($item);
        $this->actingAs($this->actor())->putJson(route('admin.navigation.update'), ['revision'=>0,'items'=>$items])->assertOk();
        $this->assertNotContains('automations.index', $this->destinations($layout->menu($this->actor('Administrador',['parent-only','child-only']))));
        $this->assertContains('automations.index', $this->destinations($layout->menu($this->actor('Empleado',['parent-only','child-only']))));
        foreach ([999999, Role::findByName('Cliente')->id, Role::findOrCreate('Foreign', 'api')->id] as $invalidRole) {
            $items[0]['roles'] = [$invalidRole];
            $this->actingAs($this->actor())->putJson(route('admin.navigation.update'), ['revision'=>1,'items'=>$items])->assertUnprocessable();
        }
    }

    public function test_cycles_and_unknown_ids_are_rejected_without_saving(): void
    {
        $this->actingAs($admin=$this->actor());$layout=app(NavigationLayout::class);$items=$this->payload($layout);
        foreach($items as &$item)if($item['id']==='group:open')$item['parent']='group:open';unset($item);
        $this->putJson(route('admin.navigation.update'),['revision'=>0,'items'=>$items])->assertUnprocessable();
        $items=$this->payload($layout);$items[0]['id']='unknown';
        $this->putJson(route('admin.navigation.update'),['revision'=>0,'items'=>$items])->assertUnprocessable();
        $this->assertSame(0,DB::table('settings')->count());
    }
    public function test_new_screen_is_automatically_uncategorized_but_actions_callbacks_and_context_routes_are_excluded(): void
    {
        Route::middleware('auth')->get('/navigation-new-screen',[AdminNavigationFixtureController::class,'index'])->name('new-screen.index');
        Route::middleware('auth')->post('/navigation-new-action',[AdminNavigationFixtureController::class,'index'])->name('new-action.index');
        Route::middleware('auth')->get('/navigation-callback',[AdminNavigationFixtureController::class,'index'])->name('new-oauth.callback');
        Route::middleware('auth')->get('/navigation-record/{id}',[AdminNavigationFixtureController::class,'show'])->name('new-record.show');
        $nodes=app(NavigationLayout::class)->catalog();
        $screen=collect($nodes)->firstWhere('destination','new-screen.index');
        $this->assertSame(NavigationLayout::UNCATEGORIZED,$screen['parent']);
        $destinations=array_column($nodes,'destination');
        foreach(['new-action.index','new-oauth.callback','new-record.show'] as $name)$this->assertNotContains($name,$destinations);
        $this->assertNotContains('new-screen.index',$this->destinations(app(NavigationLayout::class)->menu($this->actor('Empleado'))));
    }

    public function test_only_superadmin_can_hide_menu_and_hidden_parent_cannot_be_bypassed_by_moving_child(): void
    {
        $layout=app(NavigationLayout::class);
        $items=$this->payload($layout,true);
        foreach($items as &$item)if($item['id']==='group:open')$item['hidden']=true;unset($item);
        $this->actingAs($this->actor('Administrador',[],true))->putJson(route('admin.navigation.update'),['revision'=>0,'items'=>$items])->assertOk();
        $this->assertNotContains('admin.navigation.index',$this->destinations($layout->menu($this->actor())));

        $items=$this->payload($layout);
        foreach($items as &$item)if($item['text']==='Menu editor')$item['text']='Updated while hidden';unset($item);
        $this->actingAs($this->actor())->putJson(route('admin.navigation.update'),['revision'=>1,'items'=>$items])->assertOk();
        $this->assertTrue($layout->effective()['group:open']['hidden']);

        $items=$this->payload($layout);
        foreach($items as &$item)if($item['text']==='Updated while hidden')$item['parent']=null;unset($item);
        $this->actingAs($this->actor())->putJson(route('admin.navigation.update'),['revision'=>2,'items'=>$items])->assertForbidden();
        $items=$this->payload($layout);
        $items=array_values(array_filter($items,fn ($item)=>$item['id']!=='group:open'));
        $this->actingAs($this->actor())->putJson(route('admin.navigation.update'),['revision'=>2,'items'=>$items])->assertForbidden();
        $items=$this->payload($layout);
        foreach($items as &$item)if($item['id']==='group:open')$item['hidden']=false;unset($item);
        $this->actingAs($this->actor())->putJson(route('admin.navigation.update'),['revision'=>2,'items'=>$items])->assertForbidden();
        $items=$this->payload($layout);
        foreach($items as &$item)if($item['id']==='group:open')$item['hidden']=false;unset($item);
        $this->actingAs($this->actor('Administrador',[],true))->putJson(route('admin.navigation.update'),['revision'=>2,'items'=>$items])->assertOk();
        $this->assertContains('admin.navigation.index',$this->destinations($layout->menu($this->actor())));

        $items=$this->payload($layout);
        $items[0]['hidden']=true;
        $this->actingAs($this->actor())->putJson(route('admin.navigation.update'),['revision'=>3,'items'=>$items])->assertForbidden();
        $this->post(route('admin.navigation.update'),['_method'=>'PUT','revision'=>3,'items_json'=>json_encode($items)],['Accept'=>'application/json'])->assertForbidden();
        $this->assertSame(3,$layout->stored()['revision']);
    }
}
class AdminNavigationFixtureController { public function index() {} public function show() {} }
