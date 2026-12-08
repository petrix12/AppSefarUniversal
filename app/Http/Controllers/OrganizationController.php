<?php

namespace App\Http\Controllers;

use App\Models\OrganizationPosition;
use App\Models\User;
use App\Services\EmployeeIndicators;
use App\Services\EmployeeExternalIndicators;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class OrganizationController extends Controller
{
    public function index()
    {
        $positions = OrganizationPosition::query()->with(['user:id,name', 'user.roles', 'secondaryManager.user.roles'])
            ->orderBy('sort_order')->get();

        return view('organization.index', [
            'positions' => $positions,
            'children' => $positions->groupBy(fn ($position) => $position->reports_to_id ?? 'root'),
            'linkedCount' => $positions->filter(fn ($position) => ! $position->is_vacant && $position->user?->isInternalUser())->count(),
            'occupiedCount' => $positions->where('is_vacant', false)->count(),
            'vacancyCount' => $positions->where('is_vacant', true)->count(),
        ]);
    }

    public function show(Request $request, OrganizationPosition $position, EmployeeIndicators $indicators, EmployeeExternalIndicators $external)
    {
        $data = $request->validate(['days' => ['sometimes', Rule::in([7, 30, 90])]]);
        $position->load(['user.roles', 'manager.user.roles', 'secondaryManager.user.roles']);
        $days = (int) ($data['days'] ?? 30);
        $account = ! $position->is_vacant && $position->user?->isInternalUser() ? $position->user : null;

        return view('organization.show', [
            'position' => $position, 'account' => $account, 'days' => $days,
            'indicators' => $account ? $indicators->forUser($account, $days) : null,
            'externalSources' => $account ? $external->forPosition($position) : [],
            'users' => User::internalUsers()->select('id', 'name', 'email')
                ->whereNotIn('id', OrganizationPosition::where('id', '!=', $position->id)->whereNotNull('user_id')->pluck('user_id'))
                ->orderBy('name')->get(),
        ]);
    }

    public function update(Request $request, OrganizationPosition $position)
    {
        if ($request->boolean('clear_occupant')) {
            $request->merge([
                'user_id' => null, 'employee_name' => '',
                'hubspot_employee_id' => null, 'monday_employee_id' => null, 'teamleader_employee_id' => null,
            ]);
        }
        foreach (['hubspot_employee_id', 'monday_employee_id', 'teamleader_employee_id'] as $field) {
            if ($request->has($field) && is_string($request->input($field))) {
                $request->merge([$field => strtolower(trim($request->input($field)))]);
            }
        }
        $data = $request->validate([
            'title' => ['required', 'string', 'max:255'],
            'employee_name' => ['nullable', 'string', 'max:255'],
            'department' => ['required', 'string', 'max:255'],
            'user_id' => ['nullable', 'integer', 'exists:users,id', Rule::unique('organization_positions', 'user_id')->ignore($position->id)],
            'hubspot_employee_id' => ['nullable', 'string', 'max:64', 'regex:/^[1-9][0-9]*$/', Rule::unique('organization_positions', 'hubspot_employee_id')->ignore($position->id)],
            'monday_employee_id' => ['nullable', 'string', 'max:64', 'regex:/^[1-9][0-9]*$/', Rule::unique('organization_positions', 'monday_employee_id')->ignore($position->id)],
            'teamleader_employee_id' => ['nullable', 'uuid', Rule::unique('organization_positions', 'teamleader_employee_id')->ignore($position->id)],
        ]);
        if (! empty($data['user_id']) && ! User::internalUsers()->whereKey($data['user_id'])->exists()) {
            throw ValidationException::withMessages(['user_id' => 'Selecciona una cuenta interna; los clientes no pueden ocupar cargos del equipo.']);
        }
        $data['user_id'] = $data['user_id'] ?? null;
        $data['employee_name'] = $data['user_id']
            ? User::findOrFail($data['user_id'])->name
            : trim((string) ($data['employee_name'] ?? ''));
        $data['is_vacant'] = ! $data['user_id'] && ($data['employee_name'] === '' || mb_strtolower($data['employee_name']) === 'vacante');
        if ($data['is_vacant']) {
            $data['employee_name'] = '';
            $data['user_id'] = null;
            $data['hubspot_employee_id'] = null;
            $data['monday_employee_id'] = null;
            $data['teamleader_employee_id'] = null;
        }
        // A change of app identity must not inherit another person's remote IDs.
        if ((string) $position->user_id !== (string) $data['user_id']) {
            $data['hubspot_employee_id'] = null;
            $data['monday_employee_id'] = null;
            $data['teamleader_employee_id'] = null;
        }
        $position->update($data);

        return redirect()->route('organization.show', $position)->with('success', 'Cargo y cuenta actualizados.');
    }
}
