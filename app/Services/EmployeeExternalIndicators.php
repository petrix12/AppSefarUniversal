<?php

namespace App\Services;

use App\Models\OrganizationPosition;
use App\Models\MondayItem;
use App\Models\TlDeal;
use App\Models\TlProject;
use App\Models\Negocio;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class EmployeeExternalIndicators
{
    public function forPosition(OrganizationPosition $position): array
    {
        return [
            'hubspot' => $this->hubspot($position),
            'monday' => $this->monday($position),
            'teamleader' => $this->teamleader($position),
        ];
    }

    private function hubspot(OrganizationPosition $position): array
    {
        $base = $this->entry('HubSpot');
        if (! Schema::hasTable('negocios') || ! Schema::hasColumn('negocios', 'hubspot_id') || ! Schema::hasColumn('negocios', 'hubspot_owner_id')) {
            return $base;
        }

        $owner = $position->hubspot_employee_id;
        if ($owner === null || trim((string) $owner) === '') {
            return $base;
        }

        $columns = ['id', 'hubspot_id', 'hubspot_owner_id'];
        foreach (['updated_at', 'dealstage'] as $column) {
            if (Schema::hasColumn('negocios', $column)) {
                $columns[] = $column;
            }
        }
        $canonical = fn () => Negocio::query()
            ->whereNotNull('negocios.hubspot_id')
            ->where('negocios.hubspot_id', '!=', '')
            ->where('negocios.hubspot_owner_id', (string) $owner)
            ->whereNotExists(function ($newer) use ($columns): void {
                $newer->selectRaw('1')->from('negocios as newer')
                    ->whereColumn('newer.hubspot_id', 'negocios.hubspot_id');
                if (in_array('updated_at', $columns, true)) {
                    $newer->where(function ($ordering): void {
                        $ordering->whereColumn('newer.updated_at', '>', 'negocios.updated_at')
                            ->orWhere(function ($tie): void {
                                $tie->whereColumn('newer.updated_at', 'negocios.updated_at')
                                    ->whereColumn('newer.id', '>', 'negocios.id');
                            })
                            ->orWhere(function ($bothWithoutDate): void {
                                $bothWithoutDate->whereNull('newer.updated_at')->whereNull('negocios.updated_at')
                                    ->whereColumn('newer.id', '>', 'negocios.id');
                            })
                            ->orWhere(function ($newerHasDate): void {
                                $newerHasDate->whereNotNull('newer.updated_at')->whereNull('negocios.updated_at');
                            });
                    });
                } else {
                    $newer->whereColumn('newer.id', '>', 'negocios.id');
                }
            });
        $total = (clone $canonical())->count();
        $metrics = [['label' => 'Negocios', 'value' => $total]];
        if (in_array('dealstage', $columns, true)) {
            $stages = (clone $canonical())->selectRaw("COALESCE(NULLIF(dealstage, ''), 'Sin etapa') as stage, COUNT(*) as aggregate")
                ->groupBy('stage')->get();
            foreach ($stages as $stage) {
                $metrics[] = ['label' => (string) $stage->stage, 'value' => (int) $stage->aggregate];
            }
        }
        $base['status'] = 'Datos locales disponibles';
        $base['metrics'] = $metrics;
        $base['updated_at'] = in_array('updated_at', $columns, true) ? (clone $canonical())->max('updated_at') : null;
        $base['note'] = in_array('updated_at', $columns, true)
            ? 'Estado actual disponible en Sefar, sin filtro de período. La fecha refleja la última modificación del negocio, no la sincronización.'
            : 'Estado actual disponible en Sefar, sin filtro de período. No se dispone de fecha de modificación ni de sincronización fiable.';

        return $base;
    }

    private function monday(OrganizationPosition $position): array
    {
        $base = $this->entry('Monday.com');
        if ($position->monday_employee_id === null || trim((string) $position->monday_employee_id) === ''
            || ! Schema::hasTable('monday_items') || ! Schema::hasTable('monday_item_values')
            || ! Schema::hasColumn('monday_item_values', 'value') || ! Schema::hasColumn('monday_item_values', 'item_id')) {
            return $base;
        }

        $itemQuery = MondayItem::query();
        if (Schema::hasColumn('monday_items', 'deleted_at')) {
            $itemQuery->whereNull('monday_items.deleted_at');
        }
        if (Schema::hasColumn('monday_items', 'state')) {
            $itemQuery->where('monday_items.state', 'active');
        }
        if (Schema::hasColumn('monday_items', 'remote_deleted_at')) {
            $itemQuery->whereNull('monday_items.remote_deleted_at');
        }
        if (Schema::hasColumn('monday_items', 'board_id') && Schema::hasTable('monday_boards')
            && (Schema::hasColumn('monday_boards', 'state') || Schema::hasColumn('monday_boards', 'remote_deleted_at'))) {
            $itemQuery->whereExists(function ($board): void {
                $board->selectRaw('1')->from('monday_boards as mb')->whereColumn('mb.id', 'monday_items.board_id');
                if (Schema::hasColumn('monday_boards', 'state')) {
                    $board->where(fn ($state) => $state->whereNull('mb.state')->orWhere('mb.state', 'active'));
                }
                if (Schema::hasColumn('monday_boards', 'remote_deleted_at')) {
                    $board->whereNull('mb.remote_deleted_at');
                }
                if (Schema::hasColumn('monday_boards', 'object_type')) {
                    $board->where(fn ($type) => $type->whereNull('mb.object_type')->orWhere('mb.object_type', '!=', 'sub_items_board'));
                }
            });
        }
        $employeeId = (string) $position->monday_employee_id;
        $itemQuery->whereExists(function ($values) use ($employeeId): void {
            $values->selectRaw('1')->from('monday_item_values as miv')
                ->whereColumn('miv.item_id', 'monday_items.id')
                ->where(function ($assigned) use ($employeeId): void {
                    if (DB::connection()->getDriverName() === 'sqlite') {
                        $assigned->whereRaw("EXISTS (SELECT 1 FROM json_each(json_extract(miv.value, '$.personsAndTeams')) AS person WHERE json_extract(person.value, '$.kind') = 'person' AND CAST(json_extract(person.value, '$.id') AS TEXT) = ?)", [$employeeId]);
                    } else {
                        $assigned->whereJsonContains('miv.value->personsAndTeams', ['id' => ctype_digit($employeeId) ? (int) $employeeId : $employeeId, 'kind' => 'person']);
                        if (ctype_digit($employeeId)) {
                            $assigned->orWhereJsonContains('miv.value->personsAndTeams', ['id' => $employeeId, 'kind' => 'person']);
                        }
                    }
                });
        });
        $count = (clone $itemQuery)->count('monday_items.id');
        $base['status'] = 'Datos locales disponibles';
        $base['metrics'] = [['label' => 'Elementos asignados', 'value' => $count]];
        $base['updated_at'] = Schema::hasColumn('monday_items', 'last_synced_at') ? (clone $itemQuery)->max('monday_items.last_synced_at') : null;
        $base['note'] = 'Elementos asignados al empleado en las columnas de personas de Monday, sin filtro de período. No confirma tareas completadas.';

        return $base;
    }

    private function teamleader(OrganizationPosition $position): array
    {
        $base = $this->entry('Teamleader');
        $employee = $position->teamleader_employee_id;
        if ($employee === null || trim((string) $employee) === ''
            || (! Schema::hasTable('tl_deals') && ! Schema::hasTable('tl_projects'))) {
            return $base;
        }

        $metrics = [];
        foreach (['tl_deals' => 'Negocios', 'tl_projects' => 'Proyectos'] as $table => $label) {
            if (! Schema::hasTable($table) || ! Schema::hasColumn($table, 'responsible_user_id')) {
                continue;
            }
            $query = ($table === 'tl_deals' ? TlDeal::query() : TlProject::query())->where('responsible_user_id', (string) $employee);
            if ($table === 'tl_projects' && Schema::hasColumn($table, 'status')) {
                $query->where(fn ($q) => $q->whereNull('status')->orWhereNotIn('status', ['crm_deleted', 'crm_excluded']));
            }
            $metrics[] = ['label' => $label, 'value' => (clone $query)->count()];
            if (Schema::hasColumn($table, 'status')) {
                foreach ((clone $query)->select('status', DB::raw('COUNT(*) as aggregate'))->groupBy('status')->get() as $row) {
                    $metrics[] = ['label' => $label . ' · ' . ($row->status ?: 'Sin estado'), 'value' => (int) $row->aggregate];
                }
            }
        }
        if ($metrics === []) {
            return $base;
        }
        $base['status'] = 'Datos locales disponibles';
        $base['metrics'] = $metrics;
        $base['note'] = 'Estado actual disponible en Sefar, sin filtro de período. Las fechas de actualización de filas no confirman una sincronización completa.';

        return $base;
    }

    private function entry(string $title): array
    {
        return ['title' => $title, 'status' => 'Sin datos locales atribuibles', 'updated_at' => null, 'metrics' => [], 'note' => 'Vincula la identidad de este empleado y comprueba que la fuente tenga datos sincronizados en Sefar.'];
    }
}
