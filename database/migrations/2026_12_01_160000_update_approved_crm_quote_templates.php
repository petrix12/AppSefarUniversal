<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration {
    public function up(): void
    {
        // Deployments may still have a config cache from before these templates existed.
        $defaults=require config_path('crm_quotes.php');
        $approved=require config_path('crm_quote_approved.php');
        $definitions=[
            'spain'=>['names'=>['Recurso de Alzada','Estrategia Jurídico-Administrativa','Estrategia Jurídico Administrativa'],'slug'=>'estrategia-juridico-administrativa-espana'],
            'portugal'=>['names'=>['Auditoría de Expedientes','Auditoria de Expedientes','Auditoría Integral de Expedientes Portugal','Auditoría Integral de Expedientes de Portugal'],'slug'=>'auditoria-integral-expedientes-portugal'],
        ];
        foreach ($definitions as $key=>$definition) {
            $service=DB::table('servicios')->whereIn('nombre',$definition['names'])->first();
            $existing=$service?DB::table('crm_quote_templates')->where('servicio_id',$service->id)->first():null;
            $existing ??= DB::table('crm_quote_templates')->where('slug',$definition['slug'])->first();
            $content=array_replace($defaults['strategy'],$approved[$key]);
            $data=['name'=>$content['service_name'],'content'=>json_encode($content,JSON_UNESCAPED_UNICODE),'updated_at'=>now()];
            if ($service) $data['servicio_id']=$service->id;
            if ($existing) DB::table('crm_quote_templates')->where('id',$existing->id)->update($data+['revision'=>$existing->revision+1]);
            else DB::table('crm_quote_templates')->insert($data+['slug'=>$definition['slug'],'created_at'=>now()]);
        }
    }
    public function down(): void
    {
        // Approved template revisions and existing sent proposals must be preserved.
    }
};
