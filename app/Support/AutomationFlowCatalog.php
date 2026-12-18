<?php

namespace App\Support;

use App\Models\{AutomationRule, AutomationWebhookSource, CustomFieldDefinition, User, WorkflowBoard};
use Illuminate\Support\Facades\Schema;

class AutomationFlowCatalog
{
    public function forEditor(AutomationRule $rule): array
    {
        $fields=Schema::hasTable('custom_field_definitions')
            ? CustomFieldDefinition::forEntity('client')->orderBy('sort_order')->get(['key','label','data_type','options','is_active'])->toArray() : [];
        $boards=Schema::hasTable('workflow_boards') && Schema::hasTable('workflow_stages')
            ? WorkflowBoard::with('stages:id,workflow_board_id,name,is_active')->orderBy('name')->get(['id','name','is_active'])->toArray() : [];
        $sources=Schema::hasTable('automation_webhook_sources')
            ? AutomationWebhookSource::orderBy('name')->get(['name','source_key','allowed_events','allowed_data_fields','is_enabled'])->map(fn ($source)=>[
                'name'=>$source->name,'events'=>collect($source->allowed_events)->map(fn ($event)=>[
                    'value'=>'webhook.'.$source->source_key.'.'.$event,'label'=>$source->name.' · '.$event,
                    'fields'=>$source->allowed_data_fields??[],'enabled'=>$source->is_enabled,
                ])->all(),
            ])->all() : [];
        $staff=User::whereHas('roles')->whereDoesntHave('roles',fn ($q)=>$q->where('name','Cliente'))
            ->orderBy('name')->limit(250)->get(['id','name'])->map(fn ($user)=>['id'=>$user->id,'name'=>$user->name])->all();
        $clientId=data_get($rule->trigger_config,'client_id');
        $client=$clientId ? User::whereKey($clientId)->whereHas('roles',fn ($q)=>$q->where('name','Cliente'))->first(['id','name']) : null;
        $captures=Schema::hasTable('crm_capture_assets')?\App\Models\CrmCaptureAsset::get(['id','type','name','fields'])->toArray():[];
        return ['fields'=>$fields,'boards'=>$boards,'sources'=>$sources,'staff'=>$staff,'captures'=>$captures,
            'selectedClient'=>$client?['id'=>$client->id,'name'=>$client->name]:null];
    }

    public static function triggerLabel(AutomationRule $rule): string
    {
        if ($rule->trigger_type==='date_field') return 'Llega una fecha';
        if ($rule->trigger_type==='schedule') return 'Se cumple un horario';
        return match($rule->trigger_event) {
            'client.field_changed'=>'Cambia un dato',
            'workflow.transitioned'=>'Cambia de etapa',
            'crm.form_submitted'=>'Se envía un formulario',
            'crm.cta_clicked'=>'Se ejecuta un CTA',
            default=>str_starts_with((string)$rule->trigger_event,'webhook.')?'Llega un aviso externo':'Ocurre un evento personalizado',
        };
    }

    public static function actionLabel(string $type): string
    {
        return ['create_task'=>'Crear tarea','notify_user'=>'Enviar aviso','set_custom_field'=>'Actualizar un dato','move_workflow'=>'Mover de etapa'][$type]??'Acción personalizada';
    }
}
