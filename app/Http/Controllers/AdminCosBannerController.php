<?php

namespace App\Http\Controllers;

use App\Services\CosBanner;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

class AdminCosBannerController extends Controller
{
    private function authorizeAdministrator(Request $request): void
    {
        $user = $request->user();
        abort_unless($user && $user->email_verified_at && ! $user->hasRole('Cliente') && ($user->hasRole('Administrador') || $user->isSuperadmin()), 403);
    }

    public function edit(Request $request, CosBanner $banner)
    {
        $this->authorizeAdministrator($request);
        abort_unless(Schema::hasTable('settings'), 503, 'La configuración del COS no está disponible.');
        return view('admin.cos-banner.edit', ['configuration' => $banner->configuration()]);
    }

    public function update(Request $request, CosBanner $banner)
    {
        $this->authorizeAdministrator($request);
        abort_unless(Schema::hasTable('settings'), 503, 'La configuración del COS no está disponible.');
        $data = $request->validate([
            'image' => ['nullable', 'image', 'mimes:jpg,jpeg,png,webp', 'max:4096'],
            'url' => ['nullable', 'url', 'regex:/^https?:\/\//i', 'max:2048'],
            'alt' => ['nullable', 'string', 'max:160'],
            'enabled' => ['nullable', 'boolean'],
        ]);

        $configuration = $banner->configuration();
        $path = $configuration['image'];
        if ($request->hasFile('image')) {
            $file = $data['image'];
            $extension = strtolower($file->extension());
            abort_unless(in_array($extension, ['jpg', 'jpeg', 'png', 'webp'], true), 422);
            $filename = (string) Str::uuid().'.'.$extension;
            $path = $file->storeAs('cos-banners', $filename, 'public');
            abort_unless($path, 500, 'No se pudo guardar la imagen.');
        }
        if (! $path) {
            return back()->withErrors(['image' => 'Selecciona una imagen para el banner.'])->withInput();
        }

        $alt = trim($data['alt'] ?? '');
        if (($data['url'] ?? null) && $request->boolean('enabled') && $alt === '') {
            $alt = 'Información destacada de Sefar Universal';
        }
        $banner->save($path, $data['url'] ?? null, $alt, $request->boolean('enabled'));
        return redirect('/admin/cos-banner')->with('status', 'Banner guardado.');
    }
}
