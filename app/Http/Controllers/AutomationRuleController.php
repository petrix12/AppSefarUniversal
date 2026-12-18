<?php

namespace App\Http\Controllers;

use App\Models\AutomationAction;
use App\Models\AutomationRule;
use App\Models\AutomationRun;
use App\Services\AutomationEngine;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use JsonException;
use App\Support\AutomationFlowCatalog;
use App\Models\User;

class AutomationRuleController extends Controller
{
    public function __construct()
    {
        $this->middleware(['auth', 'can:administrador', 'can:notCliente']);
    }

    public function listing(Request $request)
    {
        $filters=$request->validate(['q'=>'nullable|string|max:150','state'=>'nullable|in:all,active,paused']);
        $rules = AutomationRule::query()
            ->when($filters['q']??null,fn ($q,$term)=>$q->where('name','like','%'.addcslashes($term,'%_\\').'%'))
            ->when(($filters['state']??'all')!=='all',fn ($q)=>$q->where('is_active',($filters['state']??'')==='active'))
            ->with(['actions'=>fn ($query)=>$query->where('is_active',true)])
            ->withCount([
                'actions' => fn ($query) => $query->where('is_active', true),
                'runs',
            ])
            ->latest()
            ->paginate(12)->withQueryString();
        $totals=['all'=>AutomationRule::count(),'active'=>AutomationRule::active()->count(),'paused'=>AutomationRule::where('is_active',false)->count()];
        $recentRuns = AutomationRun::query()
            ->with(['rule:id,name', 'action:id,action_type'])
            ->latest()
            ->limit(15)
            ->get();

        return view('automations.index', compact('rules', 'recentRuns','filters','totals'));
    }

    public function create(Request $request)
    {
        $event = $request->query('event');
        $event = is_string($event) && (in_array($event,['crm.form_submitted','crm.cta_clicked'],true) || preg_match('/^webhook\.[A-Za-z0-9]{40}\.[A-Za-z0-9._-]{1,20}$/', $event))
            ? $event : AutomationEngine::EVENT_FIELD_CHANGED;

        $rule = new AutomationRule([
                'entity_type' => 'client',
                'trigger_type' => AutomationRule::TRIGGER_EVENT,
                'trigger_event' => $event,
                'timezone' => config('app.timezone'),
                'is_active' => false,
            ]);
        $actions=[];
        if (in_array($event,['crm.form_submitted','crm.cta_clicked'],true)) {
            $rule->entity_type='global';
            if ($request->integer('asset')>0) {
                $asset=\App\Models\CrmCaptureAsset::whereKey($request->integer('asset'))->where('type',$event==='crm.form_submitted'?'form':'cta')->firstOrFail();
                $rule->name='Seguimiento · '.$asset->name;
                $rule->conditions=['all'=>[['path'=>'capture.id','operator'=>'equals','value'=>$asset->id]]];
            }
            $actions=[['type'=>'notify_user','delay_minutes'=>0,'config'=>['title'=>'Nueva interacción en {{capture.name}}','body'=>'Se ha recibido una nueva interacción. Revisa su actividad en Formularios y CTAs.','recipient'=>'owner','send_email'=>false,'store_in_app'=>true]]];
        }
        if ($request->query('preset')==='stage-followup') {
            $rule->trigger_event=AutomationEngine::EVENT_WORKFLOW_TRANSITIONED;
            $actions=[['type'=>'create_task','delay_minutes'=>0,'config'=>['title'=>'Revisar avance de {{client.name}}','description'=>'Revisar el cambio de etapa y el siguiente paso.','assignee'=>'owner']]];
        } elseif ($request->query('preset')==='date-reminder') {
            $rule->trigger_type=AutomationRule::TRIGGER_DATE_FIELD;
            $actions=[['type'=>'notify_user','delay_minutes'=>0,'config'=>['title'=>'Revisar una fecha de {{client.name}}','body'=>'Hay una fecha del expediente que requiere atención.','recipient'=>'owner','send_email'=>false]]];
        }
        return view('automations.form', [
            'rule'=>$rule,
            'catalog'=>(new AutomationFlowCatalog)->forEditor($rule),
            'actionsJson' => $this->prettyJson($actions),
            'conditionsJson' => $this->prettyJson($rule->conditions ?? []),
            'triggerConfigJson' => $this->prettyJson([]),
        ]);
    }

    public function store(Request $request)
    {
        $payload = $this->validatedPayload($request);

        $rule = DB::transaction(function () use ($payload): AutomationRule {
            $rule = AutomationRule::create(array_merge($payload['rule'], [
                'created_by_user_id' => auth()->id(),
            ]));
            $this->replaceActions($rule, $payload['actions']);

            return $rule;
        });

        return redirect()
            ->route('automations.index')
            ->with('success', $rule->is_active ? "Automatización “{$rule->name}” creada y activa." : "Automatización “{$rule->name}” creada en pausa. Revisa la configuración antes de activarla.");
    }

    public function edit(AutomationRule $automation)
    {
        $automation->load(['actions' => fn ($query) => $query->where('is_active', true)]);

        return view('automations.form', [
            'rule' => $automation,
            'catalog'=>(new AutomationFlowCatalog)->forEditor($automation),
            'actionsJson' => $this->prettyJson($automation->actions->map(fn (AutomationAction $action) => [
                'type' => $action->action_type,
                'delay_minutes' => $action->delay_minutes,
                'config' => $action->config ?? [],
            ])->values()->all()),
            'conditionsJson' => $this->prettyJson($automation->conditions ?? []),
            'triggerConfigJson' => $this->prettyJson($automation->trigger_config ?? []),
        ]);
    }

    public function clients(Request $request)
    {
        $data=$request->validate(['q'=>['required','string','min:2','max:100']]);
        $term='%'.addcslashes($data['q'],'%_\\').'%';
        $clients=User::whereHas('roles',fn ($q)=>$q->where('name','Cliente'))
            ->where(fn ($q)=>$q->where('name','like',$term)->orWhere('email','like',$term))
            ->orderBy('name')->limit(12)->get(['id','name'])->map(fn ($user)=>['id'=>$user->id,'name'=>$user->name]);
        return response()->json(['data'=>$clients])->header('Cache-Control','private, no-store');
    }

    public function update(Request $request, AutomationRule $automation)
    {
        $payload = $this->validatedPayload($request);

        DB::transaction(function () use ($automation, $payload): void {
            $automation->update($payload['rule']);
            $this->replaceActions($automation, $payload['actions']);
        });

        return redirect()
            ->route('automations.index')
            ->with('success', 'Automatización actualizada.');
    }

    public function toggle(AutomationRule $automation)
    {
        $automation->update(['is_active' => ! $automation->is_active]);

        return back()->with('success', $automation->is_active ? 'Automatización activada.' : 'Automatización pausada.');
    }

    public function destroy(AutomationRule $automation)
    {
        $automation->delete();

        return back()->with('success', 'Automatización eliminada junto con sus acciones y ejecuciones.');
    }

    public function runDue(AutomationEngine $engine)
    {
        $result = $engine->processDueRuns(100);

        return back()->with(
            'success',
            "Acciones listas procesadas: {$result['completed']} completadas, {$result['skipped']} omitidas, {$result['failed']} fallidas."
        );
    }

    private function validatedPayload(Request $request): array
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'description' => ['nullable', 'string'],
            'entity_type' => ['required', 'in:client,global'],
            'trigger_type' => ['required', 'in:' . implode(',', AutomationRule::TRIGGER_TYPES)],
            'trigger_event' => ['nullable', 'string', 'max:100'],
            'cron_expression' => ['nullable', 'string', 'max:100'],
            'timezone' => ['required', 'timezone'],
            'trigger_config_json' => ['nullable', 'string'],
            'conditions_json' => ['nullable', 'string'],
            'actions_json' => ['required', 'string'],
            'is_active' => ['nullable', 'boolean'],
        ]);

        if ($data['trigger_type'] === AutomationRule::TRIGGER_EVENT && blank($data['trigger_event'])) {
            throw ValidationException::withMessages(['trigger_event' => 'Selecciona o escribe el evento que activa la regla.']);
        }

        if ($data['trigger_type'] === AutomationRule::TRIGGER_SCHEDULE && blank($data['cron_expression'])) {
            throw ValidationException::withMessages(['cron_expression' => 'Una regla programada requiere una expresión cron.']);
        }

        $triggerConfig = $this->decodeObject($data['trigger_config_json'] ?? '', 'trigger_config_json');
        $conditions = $this->decodeObject($data['conditions_json'] ?? '', 'conditions_json');
        $actions = $this->decodeActions($data['actions_json']);

        if ($data['trigger_type'] === AutomationRule::TRIGGER_DATE_FIELD && blank($triggerConfig['field_key'] ?? null)) {
            throw ValidationException::withMessages(['trigger_config_json' => 'Una regla por fecha requiere trigger_config.field_key.']);
        }

        if ($data['trigger_type'] === AutomationRule::TRIGGER_DATE_FIELD && $data['entity_type'] !== 'client') {
            throw ValidationException::withMessages(['entity_type' => 'Las reglas por fecha se aplican a representados.']);
        }

        if ($data['trigger_type'] === AutomationRule::TRIGGER_SCHEDULE
            && $data['entity_type'] === 'client'
            && empty($triggerConfig['client_id'])) {
            throw ValidationException::withMessages([
                'trigger_config_json' => 'Una programación para representado requiere trigger_config.client_id.',
            ]);
        }

        return [
            'rule' => [
                'name' => $data['name'],
                'description' => $data['description'] ?? null,
                'entity_type' => $data['entity_type'],
                'trigger_type' => $data['trigger_type'],
                'trigger_event' => $data['trigger_type'] === AutomationRule::TRIGGER_EVENT ? $data['trigger_event'] : null,
                'cron_expression' => $data['trigger_type'] === AutomationRule::TRIGGER_SCHEDULE ? $data['cron_expression'] : null,
                'timezone' => $data['timezone'],
                'trigger_config' => $triggerConfig ?: null,
                'conditions' => $conditions ?: null,
                'is_active' => $request->boolean('is_active'),
            ],
            'actions' => $actions,
        ];
    }

    private function replaceActions(AutomationRule $rule, array $actions): void
    {
        // Do not delete actions: runs are the audit trail and must retain the
        // version that generated them. Replacing a rule simply retires the
        // former actions and creates a new active version.
        $rule->actions()->where('is_active', true)->update(['is_active' => false]);

        foreach ($actions as $position => $action) {
            $rule->actions()->create([
                'position' => $position,
                'action_type' => $action['type'],
                'delay_minutes' => $action['delay_minutes'],
                'config' => $action['config'],
                'is_active' => true,
            ]);
        }
    }

    private function decodeObject(string $json, string $field): array
    {
        if (blank(trim($json))) {
            return [];
        }

        try {
            $value = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw ValidationException::withMessages([$field => 'El JSON no es válido.']);
        }

        if (! is_array($value)) {
            throw ValidationException::withMessages([$field => 'El valor debe ser un objeto o arreglo JSON.']);
        }

        return $value;
    }

    private function decodeActions(string $json): array
    {
        $actions = $this->decodeObject($json, 'actions_json');

        if ($actions === []) {
            throw ValidationException::withMessages(['actions_json' => 'Agrega al menos una acción.']);
        }

        foreach ($actions as $index => $action) {
            if (! is_array($action)
                || ! in_array($action['type'] ?? null, AutomationAction::TYPES, true)
                || ! is_array($action['config'] ?? null)) {
                throw ValidationException::withMessages([
                    'actions_json' => "La acción #" . ($index + 1) . ' no tiene un tipo o configuración válida.',
                ]);
            }

            $actions[$index]['delay_minutes'] = max(0, min((int) ($action['delay_minutes'] ?? 0), 525600));
        }

        return array_values($actions);
    }

    private function prettyJson(array $value): string
    {
        return json_encode($value, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '[]';
    }
}
