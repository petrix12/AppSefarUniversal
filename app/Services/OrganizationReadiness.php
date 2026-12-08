<?php

namespace App\Services;

use App\Models\OrganizationPosition;
use Illuminate\Support\Facades\Schema;

class OrganizationReadiness
{
    public function report(): array
    {
        $required = ['organization_positions', 'users', 'roles', 'model_has_roles'];
        $missing = array_values(array_filter($required, fn ($table) => ! Schema::hasTable($table)));
        if ($missing !== []) {
            return ['available' => false, 'missing_tables' => $missing];
        }

        $positions = OrganizationPosition::with('user.roles')->orderBy('id')->get();
        $sources = [];
        foreach ([
            'app' => ['employee_login_events' => ['user_id', 'logged_in_at'], 'tasks' => ['user_id', 'status']],
            'hubspot' => ['negocios' => ['hubspot_id', 'hubspot_owner_id']],
            'monday' => ['monday_items' => ['id'], 'monday_item_values' => ['item_id', 'value']],
            'teamleader' => ['tl_deals' => ['responsible_user_id'], 'tl_projects' => ['responsible_user_id']],
        ] as $source => $tables) {
            $sources[$source] = [];
            foreach ($tables as $table => $columns) {
                $sources[$source][$table] = Schema::hasTable($table)
                    && collect($columns)->every(fn ($column) => Schema::hasColumn($table, $column));
            }
        }

        $rows = $positions->map(function (OrganizationPosition $position): array {
            $linked = $position->user?->isInternalUser() ?? false;
            $state = $linked ? 'linked' : ($position->is_vacant ? 'vacant' : 'provisional');
            if ($position->user_id && ! $linked) {
                $state = 'invalid_account';
            }
            $identities = [];
            foreach (['hubspot', 'monday', 'teamleader'] as $source) {
                $field = $source.'_employee_id';
                $value = $position->getRawOriginal($field);
                $identities[$source] = filled($value) ? ($linked ? 'configured' : 'orphaned') : 'missing';
            }

            // Exclude employee names, email addresses, remote identifiers and metrics.
            return ['position_id' => $position->id, 'title' => $position->title, 'state' => $state, 'identities' => $identities];
        });

        return [
            'available' => true,
            'scope' => 'local_only',
            'counts' => ['positions' => $rows->count(), 'linked' => $rows->where('state', 'linked')->count(),
                'provisional' => $rows->where('state', 'provisional')->count(), 'vacant' => $rows->where('state', 'vacant')->count(),
                'invalid_accounts' => $rows->where('state', 'invalid_account')->count()],
            'source_schema' => $sources,
            'completion_tracking' => Schema::hasTable('tasks') && Schema::hasColumn('tasks', 'completed_at') && Schema::hasColumn('tasks', 'completed_by_user_id'),
            'sent_messages_tracking' => Schema::hasTable('communication_messages') && Schema::hasColumn('communication_messages', 'created_by') && Schema::hasColumn('communication_messages', 'sent_at'),
            'positions' => $rows->all(),
            'note' => 'Configured means a local association exists; it does not confirm remote identity, synchronization, data completeness or performance.',
        ];
    }
}
