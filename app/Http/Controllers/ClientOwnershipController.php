<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Services\ClientOwnershipService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

class ClientOwnershipController extends Controller
{
    public function assign(Request $request, User $user, ClientOwnershipService $ownership): RedirectResponse
    {
        abort_unless($ownership->canAssign($request->user(), $user), 403);
        $data = $request->validate(['owner_user_id' => ['required', 'integer']]);
        $owner = $ownership->assign($user, (int) $data['owner_user_id'], (int) $request->user()->id);

        return back()->with('owner_success', "Propietario actualizado a {$owner->user_name}.");
    }

    public function random(Request $request, User $user, ClientOwnershipService $ownership): RedirectResponse
    {
        abort_unless($ownership->canAssign($request->user(), $user), 403);
        $owner = $ownership->assignRandom($user, (int) $request->user()->id);

        return back()->with('owner_success', "Propietario asignado aleatoriamente: {$owner->user_name}.");
    }
}
