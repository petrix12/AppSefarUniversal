<?php

namespace App\Services;

use App\Models\CosStatusEmailTemplate;
use App\Models\User;
use Illuminate\Support\Facades\Schema;

class CosStatusEmailTemplates
{
    public function catalog(): array
    {
        $cos = \App\Models\Cos::orderBy('nombre')->get(['id', 'nombre']);
        $fases = \App\Models\CosFase::with('cos:id,nombre')->orderBy('orden')->get(['id', 'cos_id', 'numero', 'titulo']);
        $pasos = \App\Models\CosPaso::with('fase.cos:id,nombre')->orderBy('id')->get(['id', 'fase_id', 'numero', 'titulo']);
        $subfases = \App\Models\CosSubfase::with('paso.fase.cos:id,nombre')->orderBy('id')->get(['id', 'paso_id', 'titulo']);
        $templates = Schema::hasTable('cos_status_email_templates') ? CosStatusEmailTemplate::orderBy('scope_key')->get() : collect();
        $scopeLabels = ['default' => 'Predeterminada'];
        foreach ($cos as $item) $scopeLabels['cos:'.$item->id] = 'Proceso: '.$item->nombre;
        foreach ($fases as $item) $scopeLabels['phase:'.$item->id] = $item->cos?->nombre.' → '.$item->titulo;
        foreach ($pasos as $item) $scopeLabels['step:'.$item->id] = $item->fase?->cos?->nombre.' → '.$item->fase?->titulo.' → '.$item->titulo;
        foreach ($subfases as $item) $scopeLabels['subphase:'.$item->id] = $item->paso?->fase?->cos?->nombre.' → '.$item->paso?->titulo.' → '.$item->titulo;
        return compact('cos', 'fases', 'pasos', 'subfases', 'templates', 'scopeLabels');
    }

    public function render(User $user, array $current, ?array $previous): array
    {
        $row = null;
        if (Schema::hasTable('cos_status_email_templates')) {
            $keys = [];
            foreach (['subfase_id' => 'subphase', 'paso_id' => 'step', 'fase_id' => 'phase', 'cos_id' => 'cos'] as $field => $prefix) {
                if (!empty($current[$field])) $keys[] = $prefix.':'.$current[$field];
            }
            $keys[] = 'default';
            foreach ($keys as $key) {
                $candidate = CosStatusEmailTemplate::where('scope_key', $key)->where('enabled', true)->first();
                if ($candidate) { $row = $candidate; break; }
            }
        }
        $firstName = $user->nombres ?: ($user->name ?? '');
        $lastName = $user->apellidos ?: '';
        $vars = [
            'first_name' => $firstName, 'last_name' => $lastName,
            'full_name' => trim($firstName.' '.$lastName),
            'process_name' => $current['process_name'] ?? '', 'phase_name' => $current['phase_name'] ?? '',
            'status_name' => $current['status_name'] ?? '', 'previous_status' => $previous['status_name'] ?? '',
            'description' => $current['description'] ?? '', 'cos_url' => route('clientes.status'),
        ];
        $subject = $row?->subject ?? 'Actualización de tu proceso';
        $html = $row?->body_html ?? view('mail.cos-status-default', ['vars' => $vars])->render();
        $authoredHtml=$html;
        $captures=app(EmailCaptureBlocks::class);
        $recipient=$captures->hasReferences($html.' '.$row?->body_text) && $user->hasRole('Cliente')
            ? app(CrmCaptureLinks::class)->forEmail($user->email, [], $user) : null;
        $html=$captures->html($html,false,$recipient);
        $text = $row?->body_text;
        $substitute = fn ($value, $escape) => preg_replace_callback('/\{\{\s*([a-z_]+)\s*\}\}/i', fn ($m) => $escape ? e((string)($vars[$m[1]] ?? '')) : (string)($vars[$m[1]] ?? ''), $value);
        $subject = preg_replace('/[\r\n]+/', ' ', $substitute($subject, false));
        $html = preg_replace_callback('/\b(href|src)\s*=\s*(?:"([^"]*)"|\'([^\']*)\'|([^\s>]+))/is', function ($attribute) use ($vars) {
            $original = ($attribute[2] ?? '') ?: (($attribute[3] ?? '') ?: ($attribute[4] ?? ''));
            $url = preg_replace_callback('/\{\{\s*([a-z_]+)\s*\}\}/i', fn ($m) => strtolower($m[1]) === 'cos_url' ? e((string)$vars['cos_url']) : '', $original);
            return $attribute[1].'="'.$url.'"';
        }, $html);
        $html = app(MarketingEmailRenderer::class)->sanitize($substitute($html, true));
        $text = $text ? $substitute($text, false) : app(MarketingEmailRenderer::class)->plainText($html);
        $text=$captures->text($text,$authoredHtml,$recipient);
        return ['subject' => $subject, 'html' => $html, 'text' => $text, 'template_id' => $row?->id];
    }
}
