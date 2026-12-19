<?php

namespace Tests\Feature;

use App\Livewire\Crud\UsersTable;
use App\Models\{Lista, User, UserBulkOperation};
use App\Services\{ClientRestrictionService, HubspotService, UserBulkActions};
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\{Cache, DB, Gate, Http, Mail, Queue, Schema};
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class UserBulkActionsTest extends TestCase
{
    use \Tests\Concerns\RegistrationSchema;
    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:', 'cache.default' => 'array',
            'session.driver' => 'array', 'app.key' => 'base64:'.base64_encode(str_repeat('b', 32))]);
        DB::purge('sqlite'); Cache::flush(); Http::preventStrayRequests(); Mail::fake(); Queue::fake();
        $this->createRegistrationSchema();
        foreach (['Administrador', 'Ventas'] as $role) Role::findOrCreate($role);
        Schema::table('users', function (Blueprint $table) {
            foreach (['is_superadmin', 'owner_id', 'estado_vendedor', 'fecha_activacion_proveedor', 'email_2', 'pais_de_residencia',
                'city', 'address', 'metodo_pago_preferido', 'motivo_coordinador', 'tiene_contactos_sociales', 'hubspot_owner_id',
                'last_task_reassigned_at', 'task_reassignment_locked_at', 'task_reassignment_locked_owner_id', 'task_reassignment_locked_hubspot_owner_id'] as $column) {
                if (!Schema::hasColumn('users', $column)) $table->string($column)->nullable();
            }
        });
        Schema::create('client_chat_messages', function (Blueprint $table) { $table->id(); $table->unsignedBigInteger('client_id'); $table->text('message'); $table->timestamps(); });
        $this->artisan('migrate', ['--path' => [
            'database/migrations/2026_09_28_120000_add_genealogy_tree_id_to_users_table.php',
            'database/migrations/2026_02_25_173402_create_lists_table.php',
            'database/migrations/2026_02_25_173456_create_list_user_table.php',
            'database/migrations/2026_03_05_164004_create_hubspot_owners_table.php',
            'database/migrations/2026_03_05_164053_create_hubspot_owner_user_table.php',
            'database/migrations/2026_10_20_120000_add_client_block_fields_to_users_table.php',
            'database/migrations/2026_11_12_120000_add_client_restriction_controls.php',
            'database/migrations/2026_12_18_181000_create_user_bulk_operations_table.php',
        ]])->assertSuccessful();
        Cache::put('cos.directory.status-options.v1', [], 600);
        $this->admin = User::factory()->create(['name' => 'Administración', 'email' => 'admin@example.test'])->syncRoles('Administrador');
        $this->actingAs($this->admin);
    }

    private function clients(int $count = 2) { return User::factory()->count($count)->create()->each(fn ($user) => $user->syncRoles('Cliente')); }
    private function directory() { return Livewire::actingAs($this->admin)->test(UsersTable::class); }
    private function preview(string $name, string $html): void
    {
        if ($folder = getenv('SEFAR_SECURITY_PREVIEW_DIR')) file_put_contents($folder.'/'.$name.'.html',
            '<!doctype html><html lang="es"><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">'.
            '<link rel="stylesheet" href="http://sefar.test/vendor/adminlte/dist/css/adminlte.min.css"><link rel="stylesheet" href="http://sefar.test/css/app.css">'.
            '<link rel="stylesheet" href="http://sefar.test/css/sefar.css"><style>[wire\\:loading]{display:none}</style><body><main style="max-width:1280px;margin:auto;padding:24px">'.$html.'</main></body></html>');
    }

    public function test_selection_is_limited_to_the_page_and_cleared_when_pagination_or_filters_change(): void
    {
        $clients = $this->clients(7);
        $component = $this->directory()->set('perPage', 5)->call('selectCurrentPage');
        $this->preview('bulk-selection', $component->html());
        $this->assertEqualsCanonicalizing($clients->sortByDesc('id')->take(5)->pluck('id')->all(), $component->get('selectedIds'));
        $component->call('gotoPage', 2)->assertSet('selectedIds', [])->call('selectCurrentPage');
        $this->assertCount(2, $component->get('selectedIds'));
        $component->set('filterServicio', 'Otro servicio')->assertSet('selectedIds', [])->assertSet('bulkPreview', []);
        $component->set('perPage', 1000000)->assertSet('perPage', 10);
        $component->call('clearFilters')->call('selectCurrentPage')->set('search', 'Ninguna coincidencia')->assertSet('selectedIds', []);
    }

    public function test_off_page_and_protected_accounts_cannot_be_injected_into_the_selection(): void
    {
        $clients = $this->clients(7);
        $component = $this->directory()->set('perPage', 5);
        $component->set('selectedIds', [$clients->first()->id])->assertHasErrors('selectedIds')->assertSet('selectedIds', []);
        $super = User::factory()->create(['name' => 'Superadministrador en conflicto']);
        $super->forceFill(['is_superadmin' => true])->save();
        $component = $this->directory();
        $this->assertNotContains($super->id, $component->get('visiblePageIds'));
        $component->set('selectedIds', [$super->id])->assertHasErrors('selectedIds')->assertSet('selectedIds', []);
        $this->assertDatabaseHas('users', ['id' => $super->id]);
    }

    public function test_the_server_page_snapshot_is_locked_against_browser_updates(): void
    {
        $this->clients();
        $this->expectException(\Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException::class);
        $this->directory()->set('visiblePageIds', [999999]);
    }

    public function test_ordinary_staff_and_mixed_client_roles_cannot_use_bulk_actions_even_with_a_permissive_gate(): void
    {
        $this->clients(); Gate::before(fn () => true);
        foreach ([['Ventas'], ['Administrador', 'Cliente']] as $roles) {
            $actor = User::factory()->create()->syncRoles($roles);
            Livewire::actingAs($actor)->test(UsersTable::class)->assertDontSee('Seleccionar esta página')->call('selectCurrentPage')->assertForbidden();
        }
        $this->assertDatabaseCount('user_bulk_operations', 0);
    }

    public function test_adding_a_selection_to_a_list_preserves_contact_history_and_is_idempotent(): void
    {
        $clients = $this->clients(); $ids = $clients->pluck('id')->all();
        $list = Lista::create(['name' => 'Interesados España']);
        $list->users()->attach($clients->first()->id, ['contacted' => true, 'contacted_at' => '2026-12-01 10:00:00', 'contact_note' => 'Seguimiento existente']);
        $component = $this->directory()->set('selectedIds', $ids)->call('openBulkAction', 'list');
        $this->preview('bulk-list', $component->html());
        $operation = $component->get('bulkPreview')['id'];
        $component->set('bulkListId', (string) $list->id)->set('bulkConfirmed', true)->call('executeBulkAction')->assertHasNoErrors()->assertSet('selectedIds', []);
        $this->assertSame(2, $list->users()->count());
        $pivot = $list->users()->whereKey($clients->first()->id)->first()->pivot;
        $this->assertSame('Seguimiento existente', $pivot->contact_note); $this->assertSame(1, (int) $pivot->contacted);
        $this->assertSame('2026-12-01 10:00:00', $pivot->contacted_at);
        $result = app(UserBulkActions::class)->execute($this->admin, 'clients', 'list', $ids, ['list_id' => $list->id], $operation);
        $this->assertSame(1, $result['changed']); $this->assertDatabaseCount('user_bulk_operations', 1);
        $this->assertStringNotContainsString($clients->first()->email, DB::table('user_bulk_operations')->value('details'));
        $this->assertCount(2, UserBulkOperation::sole()->details['before']); Mail::assertNothingOutgoing(); Http::assertNothingSent();
    }

    public function test_reassignment_requires_an_active_internal_advisor_and_updates_owner_locks(): void
    {
        $clients = $this->clients(); $owner = User::factory()->create(['name' => 'Asesor'])->syncRoles('Ventas');
        DB::table('hubspot_owners')->insert(['id' => 'owner-123', 'active' => true]);
        DB::table('hubspot_owner_user')->insert(['user_id' => $owner->id, 'hubspot_owner_id' => 'owner-123']);
        $component = $this->directory()->set('selectedIds', $clients->pluck('id')->all())->call('openBulkAction', 'reassign')
            ->set('bulkOwnerId', (string) $owner->id)->set('bulkConfirmed', true);
        $component->call('executeBulkAction')->assertHasNoErrors();
        foreach ($clients as $client) {
            $client->refresh(); $this->assertSame($owner->id, (int) $client->owner_id);
            $this->assertSame('owner-123', $client->hubspot_owner_id); $this->assertNotNull($client->task_reassignment_locked_at);
            $this->assertSame($owner->id, (int) $client->task_reassignment_locked_owner_id);
        }
        Http::assertNothingSent();
    }

    public function test_invalid_advisor_leaves_the_entire_selection_unchanged(): void
    {
        $clients = $this->clients();
        $component = $this->directory()->set('selectedIds', $clients->pluck('id')->all())->call('openBulkAction', 'reassign')
            ->set('bulkOwnerId', (string) $clients->first()->id)->set('bulkConfirmed', true)->call('executeBulkAction');
        $component->assertHasErrors('bulkOwnerId');
        $this->assertSame(0, User::clients()->whereNotNull('owner_id')->count()); $this->assertDatabaseCount('user_bulk_operations', 0);
    }

    public function test_block_and_unblock_use_existing_restriction_audits_and_external_sync(): void
    {
        $clients = $this->clients(); $ids = $clients->pluck('id')->all();
        $this->directory()->set('selectedIds', $ids)->call('openBulkAction', 'block')->set('bulkReason', 'security_review')
            ->set('bulkConfirmed', true)->call('executeBulkAction')->assertHasNoErrors();
        $this->assertDatabaseCount('user_access_blocks', 2); $this->assertDatabaseCount('client_restriction_events', 2); $this->assertDatabaseCount('client_restriction_syncs', 6);
        $this->directory()->set('selectedIds', $ids)->call('openBulkAction', 'unblock')->set('bulkExplanation', 'Identidades revisadas por administración.')
            ->set('bulkConfirmed', true)->call('executeBulkAction')->assertHasNoErrors();
        $this->assertDatabaseCount('user_access_blocks', 0); $this->assertDatabaseCount('client_restriction_events', 4);
        $this->assertSame(6, DB::table('client_restriction_syncs')->where('blocked', false)->count());
        Http::assertNothingSent(); Mail::assertNothingOutgoing();
    }

    public function test_a_retired_hubspot_contact_keeps_the_whole_batch_blocked(): void
    {
        $clients = $this->clients(); $service = app(ClientRestrictionService::class);
        $service->block($clients[0], 'security_review', actor: $this->admin);
        $clients[1]->update(['hs_id' => 'contact-123']);
        $service->block($clients[1], 'retired', source: 'hubspot', actor: $this->admin);
        $this->mock(HubspotService::class)->shouldReceive('clientRetirement')->with('contact-123')->once()
            ->andReturn(['contact' => ['properties' => ['retirado' => 'true']], 'deals' => []]);
        $this->directory()->set('selectedIds', $clients->pluck('id')->all())->call('openBulkAction', 'unblock')
            ->set('bulkExplanation', 'Revisión de estado del expediente.')->set('bulkConfirmed', true)->call('executeBulkAction')->assertHasErrors('explanation');
        $this->assertDatabaseCount('user_access_blocks', 2); $this->assertDatabaseCount('user_bulk_operations', 0);
    }

    public function test_permanent_deletion_requires_the_exact_count_and_preserves_an_encrypted_audit_afterwards(): void
    {
        $clients = $this->clients(); $ids = $clients->pluck('id')->all();
        $component = $this->directory()->set('selectedIds', $ids)->call('openBulkAction', 'delete')->set('bulkConfirmed', true);
        $operation = $component->get('bulkPreview')['id'];
        $component->set('bulkDeleteConfirmation', 'ELIMINAR 1')->call('executeBulkAction')->assertHasErrors('confirmation');
        foreach ($ids as $id) $this->assertDatabaseHas('users', ['id' => $id]);
        $component->set('bulkDeleteConfirmation', 'ELIMINAR 2')->call('executeBulkAction')->assertHasNoErrors();
        foreach ($ids as $id) $this->assertDatabaseMissing('users', ['id' => $id]);
        $this->assertDatabaseHas('users', ['id' => $this->admin->id]);
        $this->assertSame($ids, UserBulkOperation::sole()->target_ids);
        $this->assertSame($clients->first()->email, UserBulkOperation::sole()->details['before'][0]['email']);
        $result = app(UserBulkActions::class)->execute($this->admin, 'clients', 'delete', $ids, ['confirmation' => 'ELIMINAR 2', 'confirmed' => true], $operation);
        $this->assertSame(2, $result['changed']); $this->assertDatabaseCount('user_bulk_operations', 1);
    }

    public function test_a_failure_mid_batch_rolls_back_all_deletions_and_the_operation(): void
    {
        $clients = $this->clients(); $dispatcher = User::getEventDispatcher();
        User::setEventDispatcher(clone $dispatcher);
        User::deleting(function ($user) use ($clients) { if ($user->id === $clients[1]->id) throw new \RuntimeException('Fixture failure'); });
        try {
            app(UserBulkActions::class)->execute($this->admin, 'clients', 'delete', $clients->pluck('id')->all(),
                ['confirmation' => 'ELIMINAR 2', 'confirmed' => true], (string) Str::uuid());
            $this->fail('Expected rollback.');
        } catch (\RuntimeException $e) { $this->assertSame('Fixture failure', $e->getMessage()); }
        finally { User::setEventDispatcher($dispatcher); }
        foreach ($clients as $client) $this->assertDatabaseHas('users', ['id' => $client->id]);
        $this->assertDatabaseCount('user_bulk_operations', 0);
    }

    public function test_export_uses_only_selected_contacts_and_never_exports_credentials_or_executable_formulas(): void
    {
        $clients = $this->clients(); $clients[0]->update(['name' => '=1+1', 'phone' => '+58 4121234567']);
        $csv = app(UserBulkActions::class)->csv($this->admin, 'clients', [$clients[0]->id]);
        $this->assertStringContainsString("'=1+1", $csv); $this->assertStringContainsString("'+58", $csv);
        $this->assertStringContainsString($clients[0]->email, $csv); $this->assertStringNotContainsString($clients[1]->email, $csv);
        $this->assertStringNotContainsString('password', $csv); $this->assertStringNotContainsString($clients[0]->password, $csv);
        $this->directory()->set('selectedIds', [$clients[0]->id])->call('openBulkAction', 'export')->set('bulkConfirmed', true)
            ->call('executeBulkAction')->assertFileDownloaded();
    }

    public function test_revoking_administrator_access_after_preview_prevents_execution(): void
    {
        $clients = $this->clients();
        $component = $this->directory()->set('selectedIds', $clients->pluck('id')->all())->call('openBulkAction', 'delete');
        $this->admin->syncRoles('Ventas');
        $component->set('bulkDeleteConfirmation', 'ELIMINAR 2')->set('bulkConfirmed', true)->call('executeBulkAction')->assertForbidden();
        foreach ($clients as $client) $this->assertDatabaseHas('users', ['id' => $client->id]);
        $this->assertDatabaseCount('user_bulk_operations', 0);
    }

    public function test_a_contact_that_becomes_internal_after_preview_stops_the_entire_batch(): void
    {
        $clients = $this->clients();
        $component = $this->directory()->set('selectedIds', $clients->pluck('id')->all())->call('openBulkAction', 'delete')
            ->set('bulkDeleteConfirmation', 'ELIMINAR 2')->set('bulkConfirmed', true);
        $clients[1]->syncRoles('Ventas');
        $component->call('executeBulkAction')->assertHasErrors('selectedIds');
        foreach ($clients as $client) $this->assertDatabaseHas('users', ['id' => $client->id]);
        $this->assertDatabaseCount('user_bulk_operations', 0);
    }

    public function test_raw_superadmin_flag_and_own_account_are_protected_regardless_of_role_conflicts(): void
    {
        $clients = $this->clients(); $clients[1]->forceFill(['is_superadmin' => true])->save();
        $this->expectException(ValidationException::class);
        try {
            app(UserBulkActions::class)->execute($this->admin, 'clients', 'delete', $clients->pluck('id')->all(),
                ['confirmation' => 'ELIMINAR 2', 'confirmed' => true], (string) Str::uuid());
        } finally {
            foreach ($clients as $client) $this->assertDatabaseHas('users', ['id' => $client->id]);
            $this->assertDatabaseCount('user_bulk_operations', 0);
        }
    }

    public function test_internal_bulk_management_is_only_available_to_superadmins_and_never_selects_their_own_account(): void
    {
        $staff = User::factory()->create()->syncRoles('Ventas');
        Livewire::actingAs($this->admin)->test(UsersTable::class, ['entityType' => 'internal'])->assertForbidden();
        $this->admin->forceFill(['is_superadmin' => true])->save();
        $component = Livewire::actingAs($this->admin)->test(UsersTable::class, ['entityType' => 'internal'])->call('selectCurrentPage');
        $this->assertSame([$staff->id], $component->get('selectedIds'));
        $component->call('openBulkAction', 'export')->assertHasNoErrors()->call('closeBulkAction')->call('openBulkAction', 'block')->assertForbidden();
        $this->assertDatabaseHas('users', ['id' => $this->admin->id]);
    }
}
