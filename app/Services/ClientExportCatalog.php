<?php

namespace App\Services;

use App\Models\{Cos,User};
use Illuminate\Support\Facades\Schema;

class ClientExportCatalog
{
    private $definitions;
    public function definitions()
    {
        return $this->definitions ??= collect(['cos','cos_fases','cos_pasos','cos_subfases'])->every(fn ($t)=>Schema::hasTable($t))
            ? Cos::with('fases.pasos.subfases')->get() : new \Illuminate\Database\Eloquent\Collection;
    }
    public function options(): array
    {
        $processes=[]; $steps=[]; $subphases=[];
        foreach ($this->definitions() as $cos) {
            $processes[$cos->id]=$cos->nombre;
            foreach ($cos->fases as $phase) foreach ($phase->pasos as $step) {
                $steps[$step->id]=['label'=>$cos->nombre.' · '.$phase->titulo.' · '.($step->nombre_corto ?: $step->titulo),'cos_id'=>$cos->id];
                foreach ($step->subfases as $sub) $subphases[$sub->id]=['label'=>$cos->nombre.' · '.$sub->titulo,'step_id'=>$step->id,'cos_id'=>$cos->id];
            }
        }
        return compact('processes','steps','subphases');
    }
    public function statuses(User $user): array
    {
        if (is_array($user->arraycos) && $user->arraycos!==[]) return app(CosStatusCatalog::class)->resolve($user->arraycos,$this->definitions());
        $stored=$user->getAttribute('export_cos_statuses');
        return is_string($stored)?(json_decode($stored,true) ?: []):[];
    }
    public function constrain($query, array $filters): void
    {
        if (empty($filters['cos_id']) && empty($filters['cos_step_id']) && empty($filters['cos_subphase_id']) && empty($filters['cos_missing'])) return;
        $ids=[];
        (clone $query)->reorder()->chunkById(500,function ($users) use (&$ids,$filters) {
            foreach ($users as $user) {
                $statuses=$this->statuses($user);
                $matches=!empty($filters['cos_missing'])?$statuses===[]:collect($statuses)->contains(function ($status) use ($filters) {
                    return (empty($filters['cos_id']) || (int)($status['cos_id']??0)===(int)$filters['cos_id'])
                        && (empty($filters['cos_step_id']) || (int)($status['paso_id']??0)===(int)$filters['cos_step_id'])
                        && (empty($filters['cos_subphase_id']) || (int)($status['subfase_id']??0)===(int)$filters['cos_subphase_id']);
                });
                if ($matches) $ids[]=(int)$user->id;
            }
        },'users.id','id');
        $query->whereIntegerInRaw('users.id',$ids);
    }
}
