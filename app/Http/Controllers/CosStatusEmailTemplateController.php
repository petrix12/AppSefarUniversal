<?php

namespace App\Http\Controllers;

use App\Models\CosStatusEmailTemplate;
use App\Services\CosStatusEmailTemplates;
use App\Services\EmailTemplateGenerator;
use App\Services\MarketingEmailRenderer;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

class CosStatusEmailTemplateController extends Controller
{
    public function __construct()
    {
        $this->middleware(['auth', 'can:administrador']);
        $this->middleware(function ($request, $next) {
            abort_if($request->user()?->hasRole('Cliente'), 403);
            return $next($request);
        });
    }

    public function templates(CosStatusEmailTemplates $service)
    {
        abort_unless(Schema::hasTable('cos_status_email_templates'), 503, 'Aplica las migraciones para administrar plantillas COS.');
        return view('cos-notifications.templates', $service->catalog() + ['editingTemplate' => null, 'templatePrompt' => app(EmailTemplateGenerator::class)->savedPrompt(), 'defaultTemplatePrompt' => app(EmailTemplateGenerator::class)->instructions()]);
    }

    public function edit(CosStatusEmailTemplate $template, CosStatusEmailTemplates $service)
    {
        return view('cos-notifications.templates', $service->catalog() + ['editingTemplate' => $template, 'templatePrompt' => app(EmailTemplateGenerator::class)->savedPrompt(), 'defaultTemplatePrompt' => app(EmailTemplateGenerator::class)->instructions()]);
    }

    public function store(Request $request, MarketingEmailRenderer $renderer) { return $this->save($request, $renderer); }
    public function update(Request $request, CosStatusEmailTemplate $template, MarketingEmailRenderer $renderer) { return $this->save($request, $renderer, $template); }

    private function save(Request $request, MarketingEmailRenderer $renderer, ?CosStatusEmailTemplate $template = null)
    {
        $data = $request->validate(['scope_key' => ['required','string','max:100'], 'subject' => ['required','string','max:255'], 'body_html' => ['required','string','max:200000'], 'body_text' => ['nullable','string','max:100000'], 'enabled' => ['sometimes','boolean']]);
        $scope = $this->resolveScope($data['scope_key']);
        $data['scope_key'] = $scope['scope_key'];
        foreach (['cos_id','fase_id','paso_id','subfase_id'] as $field) $data[$field] = $scope[$field] ?? null;
        $data['body_html'] = $renderer->sanitize($data['body_html']);
        $data['enabled'] = $request->boolean('enabled');
        $data['created_by_user_id'] = $template?->created_by_user_id ?? $request->user()->id;
        if ($template) {
            $conflict = CosStatusEmailTemplate::where('scope_key', $data['scope_key'])->whereKeyNot($template->getKey())->exists();
            if ($conflict) throw ValidationException::withMessages(['scope_key' => 'Ya existe una plantilla para ese alcance. Edita la plantilla existente.']);
            $template->update($data);
            $saved = $template;
        } else {
            $saved = CosStatusEmailTemplate::updateOrCreate(['scope_key' => $data['scope_key']], $data);
        }
        return redirect()->route('cos-notifications.templates.edit', $saved)->with('success', 'Plantilla guardada.');
    }

    private function resolveScope(string $key): array
    {
        if ($key === 'default') return ['scope_key' => 'default'];
        if (!preg_match('/^(cos|phase|step|subphase):(\d+)$/', $key, $m)) throw ValidationException::withMessages(['scope_key' => 'Selecciona un alcance COS válido.']);
        [$type, $id] = [$m[1], (int)$m[2]];
        $scope = match ($type) {
            'cos' => ($x = \App\Models\Cos::find($id)) ? ['cos_id' => $x->id] : null,
            'phase' => ($x = \App\Models\CosFase::find($id)) ? ['cos_id' => $x->cos_id, 'fase_id' => $x->id] : null,
            'step' => ($x = \App\Models\CosPaso::with('fase')->find($id)) ? ['cos_id' => $x->fase->cos_id, 'fase_id' => $x->fase_id, 'paso_id' => $x->id] : null,
            'subphase' => ($x = \App\Models\CosSubfase::with('paso.fase')->find($id)) ? ['cos_id' => $x->paso->fase->cos_id, 'fase_id' => $x->paso->fase_id, 'paso_id' => $x->paso_id, 'subfase_id' => $x->id] : null,
        };
        if (!$scope) throw ValidationException::withMessages(['scope_key' => 'El alcance seleccionado no existe.']);
        return ['scope_key' => $key] + $scope;
    }

    public function generate(Request $request, EmailTemplateGenerator $generator)
    {
        $data = $request->validate(['brief' => ['required','string','max:4000'], 'scope_key' => ['required','string','max:100'], 'system_prompt' => ['nullable','string','min:30','max:12000'], 'image_urls' => ['sometimes','array','max:4'], 'image_urls.*' => ['required','url','max:2000']]);
        $context = $this->generationContext($data['scope_key']);
        $brief = $data['brief'].' Contexto actual del COS: '.json_encode($context, JSON_UNESCAPED_UNICODE).'. Usa variables {{first_name}}, {{last_name}}, {{full_name}}, {{process_name}}, {{phase_name}}, {{status_name}}, {{previous_status}}, {{description}}, {{cos_url}}.';
        return response()->json($generator->generate($brief, route('clientes.status'), $data['system_prompt'] ?? null, $data['image_urls'] ?? []));
    }

    private function generationContext(string $scopeKey): array
    {
        if ($scopeKey === 'default') return ['process_name' => 'Proceso del representado', 'phase_name' => ''];
        if (!preg_match('/^(cos|phase|step|subphase):(\d+)$/', $scopeKey, $matches)) {
            throw ValidationException::withMessages(['scope_key' => 'Selecciona un alcance COS válido.']);
        }
        [$type, $id] = [$matches[1], (int) $matches[2]];
        $context = match ($type) {
            'cos' => ($cos = \App\Models\Cos::find($id)) ? ['process_name' => $cos->nombre, 'phase_name' => ''] : null,
            'phase' => ($phase = \App\Models\CosFase::with('cos')->find($id)) ? ['process_name' => $phase->cos->nombre, 'phase_name' => $phase->titulo] : null,
            'step' => ($step = \App\Models\CosPaso::with('fase.cos')->find($id)) ? ['process_name' => $step->fase->cos->nombre, 'phase_name' => $step->fase->titulo.' · '.$step->titulo] : null,
            'subphase' => ($subphase = \App\Models\CosSubfase::with('paso.fase.cos')->find($id)) ? ['process_name' => $subphase->paso->fase->cos->nombre, 'phase_name' => $subphase->paso->fase->titulo.' · '.$subphase->paso->titulo.' · '.$subphase->titulo] : null,
        };
        if (!$context) throw ValidationException::withMessages(['scope_key' => 'El alcance seleccionado no existe.']);
        return collect($context)->map(fn ($value) => strip_tags((string) $value))->all();
    }
}
