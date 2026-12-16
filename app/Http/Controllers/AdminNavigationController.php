<?php

namespace App\Http\Controllers;

use App\Services\NavigationLayout;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Spatie\Permission\Models\Role;

class AdminNavigationController extends Controller
{
    public function listing(NavigationLayout $layout)
    {
        abort_unless($layout->ready(), 503, 'Ejecuta las migraciones de configuración antes de organizar el menú.');
        $stored = $layout->stored();
        $superadmin = request()->user()->isSuperadmin();
        $fields = ['id', 'text', 'parent', 'position', 'group', 'destination', 'roles', 'hidden'];
        $nodes = array_values(array_map(fn ($node) => array_intersect_key($node, array_flip($fields)), $layout->effective($stored)));
        return view('admin.navigation.index', ['nodes' => $nodes, 'roles' => Role::where('guard_name', 'web')->where('name', '!=', 'Cliente')->orderBy('name')->get(['id', 'name']), 'revision' => $stored['revision'] ?? 0, 'superadmin' => $superadmin]);
    }

    public function update(Request $request, NavigationLayout $layout)
    {
        // Form-encoded method spoofing works on hosts that reject raw PUT bodies.
        if ($request->has('items_json')) {
            $encoded=$request->validate(['items_json'=>['required','string','max:1000000']])['items_json'];
            try { $items=json_decode($encoded,true,512,JSON_THROW_ON_ERROR); }
            catch (\JsonException) { throw \Illuminate\Validation\ValidationException::withMessages(['items'=>'Los datos del menú no son válidos. Recarga el editor.']); }
            $request->merge(['items'=>$items]);
        }
        $superadmin = $request->user()->isSuperadmin();
        $submittedItems = $request->input('items');
        if (! $superadmin && is_array($submittedItems)) {
            foreach ($submittedItems as $item) {
                abort_if(is_array($item) && array_key_exists('hidden', $item), 403, 'Solo un superadministrador puede ocultar elementos del menú.');
            }
        }
        $data = $request->validate([
            'revision' => ['required', 'integer', 'min:0'],
            'items' => ['required', 'array', 'min:1', 'max:2000'],
            'items.*' => ['required', 'array:'.($superadmin ? 'id,text,parent,position,roles,hidden' : 'id,text,parent,position,roles')],
            'items.*.id' => ['required', 'string', 'max:100'],
            'items.*.text' => ['required', 'string', 'max:90', 'not_regex:/[<>\x00-\x1F]/u'],
            'items.*.parent' => ['present', 'nullable', 'string', 'max:100'],
            'items.*.position' => ['required', 'integer', 'min:0', 'max:10000'],
            'items.*.roles' => ['sometimes', 'nullable', 'array', 'max:500'],
            'items.*.roles.*' => ['integer', Rule::exists('roles', 'id')->where('guard_name', 'web')->whereNot('name', 'Cliente')],
            'items.*.hidden' => [$superadmin ? 'sometimes' : 'prohibited', 'boolean'],
        ]);
        $layout->save($data['items'], (int) $data['revision'], $request->user());
        return response()->json(['message' => 'Menú actualizado.', 'revision' => (int) $data['revision'] + 1]);
    }
}
