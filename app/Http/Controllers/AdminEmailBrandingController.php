<?php

namespace App\Http\Controllers;

use App\Services\AppEmailBranding;
use Illuminate\Http\Request;
use Illuminate\Support\HtmlString;

class AdminEmailBrandingController extends Controller
{
    public function edit(AppEmailBranding $branding)
    {
        return view('admin.email-branding', ['branding' => $branding->get()]);
    }

    public function update(Request $request, AppEmailBranding $branding)
    {
        $branding->save($this->validated($request));

        return redirect()->route('admin.email-branding.edit')->with('success', 'Identidad de los correos guardada.');
    }

    public function preview(Request $request, AppEmailBranding $branding)
    {
        $values = $branding->normalize($this->validated($request));
        $html = view('mail.layouts.base', [
            'branding' => $values,
            'title' => 'Vista previa del correo',
            'preheader' => 'Ejemplo de la identidad visual configurada.',
            'badge' => 'VISTA PREVIA',
            'slot' => new HtmlString('<h1>Un mensaje para ti</h1><p>Este es un ejemplo de cómo se verá el contenido dentro de la plantilla de Sefar Universal.</p><p><a class="button sefar-email-action" href="https://app.sefaruniversal.com" style="display:inline-block;padding:12px 20px">Continuar</a></p>'),
        ])->render();

        return response()->json(['html' => $html]);
    }

    private function validated(Request $request): array
    {
        $data = $request->validate([
            'primary' => ['required', 'string', 'regex:/\A#[0-9a-fA-F]{6}\z/'],
            'accent' => ['required', 'string', 'regex:/\A#[0-9a-fA-F]{6}\z/'],
            'page' => ['required', 'string', 'regex:/\A#[0-9a-fA-F]{6}\z/'],
            'support_email' => ['required', 'email:rfc', 'max:254'],
            'support_phone' => ['required', 'string', 'max:32', 'regex:/\A[+0-9().\-\s]+\z/'],
            'support_name' => ['required', 'string', 'max:80'],
            'brand_name' => ['required', 'string', 'max:80'],
            'footer_text' => ['required', 'string', 'max:160'],
            'logo_width' => ['required', 'integer', 'between:80,240'],
            'logo_url' => ['nullable', 'string', 'max:2048', function (string $attribute, mixed $value, \Closure $fail): void {
                if ($value === null || $value === '') {
                    return;
                }
                $parts = parse_url($value);
                if (! is_array($parts) || filter_var($value, FILTER_VALIDATE_URL) === false
                    || strtolower((string) ($parts['scheme'] ?? '')) !== 'https' || blank($parts['host'] ?? null)
                    || isset($parts['user']) || isset($parts['pass']) || isset($parts['query']) || isset($parts['fragment'])) {
                    $fail('El logo debe usar una URL HTTPS sin credenciales ni parámetros.');
                }
            }],
        ]);

        return $data;
    }
}
