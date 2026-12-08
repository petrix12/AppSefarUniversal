<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Models\OrganizationPosition;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Spatie\Permission\Models\Role;

class CrmInternalUserController extends Controller
{
    public function create(Request $request)
    {
        abort_unless(auth()->user()?->isSuperadmin(), 403);

        $data = $request->validate(['organization_position' => ['nullable', 'integer', 'exists:organization_positions,id']]);
        $position = ! empty($data['organization_position']) ? OrganizationPosition::findOrFail($data['organization_position']) : null;
        abort_if($position?->user_id, 422, 'Este cargo ya tiene una cuenta. Revísala desde el organigrama.');

        return view('crm.internal-users.create', [
            'organizationPosition' => $position,
            'roles' => Role::query()->where('guard_name', 'web')->whereNotIn('name', ['Cliente', 'Administrador'])->orderBy('name')->get(),
        ]);
    }

    public function store(Request $request)
    {
        abort_unless(auth()->user()?->isSuperadmin(), 403);

        $roles = Role::query()->where('guard_name', 'web')->whereNotIn('name', ['Cliente', 'Administrador'])->pluck('name')->all();
        $data = $request->validate([
            'name' => ['required', 'string', 'max:254'],
            'email' => ['required', 'email', 'max:255', Rule::unique('users', 'email')],
            'phone' => ['nullable', 'string', 'max:80'],
            'roles' => ['required', 'array', 'min:1'],
            'roles.*' => ['required', 'string', Rule::in($roles)],
            'organization_position' => ['nullable', 'integer', 'exists:organization_positions,id'],
        ]);

        $user = DB::transaction(function () use ($data): User {
            $position = ! empty($data['organization_position'])
                ? OrganizationPosition::query()->lockForUpdate()->findOrFail($data['organization_position']) : null;
            if ($position?->user_id) {
                throw ValidationException::withMessages(['organization_position' => 'Este cargo ya tiene una cuenta vinculada.']);
            }
            $user = User::create([
                'name' => $data['name'],
                'email' => strtolower($data['email']),
                'phone' => $data['phone'] ?? null,
                'password' => Hash::make(Str::random(64)),
                'email_verified_at' => now(),
            ]);
            // User's legacy creation hook defaults unassigned accounts to Cliente.
            // Replacing the roles inside this transaction ensures this flow always
            // finishes as an internal account before it becomes visible.
            $user->syncRoles($data['roles']);
            if ($position) {
                $position->update([
                    'user_id' => $user->id, 'employee_name' => $user->name, 'is_vacant' => false,
                    'hubspot_employee_id' => null, 'monday_employee_id' => null, 'teamleader_employee_id' => null,
                ]);
            }

            return $user;
        });

        try {
            $status = Password::broker()->sendResetLink(['email' => $user->email]);
        } catch (\Throwable $exception) {
            Log::warning('CRM: no se pudo enviar el enlace inicial a una cuenta interna', [
                'user_id' => $user->id,
                'exception_type' => $exception::class,
            ]);
            $status = Password::RESET_THROTTLED;
        }

        $redirect = ! empty($data['organization_position'])
            ? redirect()->route('organization.show', $data['organization_position'])
            : redirect()->route('crm.internal-users.index');

        return $redirect->with(
            $status === Password::RESET_LINK_SENT ? 'success' : 'warning',
            $status === Password::RESET_LINK_SENT
                ? 'Cuenta interna creada. Enviamos un enlace para que establezca su contraseña.'
                : 'La cuenta interna se creó, pero no se pudo enviar el enlace. Puede solicitarlo desde «Olvidé mi contraseña». '
        );
    }

    public function destroy(User $user)
    {
        abort_unless(auth()->user()?->isSuperadmin(), 403);
        abort_unless($user->isInternalUser(), 404);
        abort_if($user->isSuperadmin(), 403, 'Retira primero la marca de superadmin.');

        $name = $user->name;
        $user->delete();

        return redirect()->route('crm.internal-users.index')->with('success', "Se eliminó la cuenta interna de {$name}.");
    }
}
