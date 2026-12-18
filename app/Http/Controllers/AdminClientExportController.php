<?php

namespace App\Http\Controllers;

use App\Exports\ClientRegistrationExport;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Maatwebsite\Excel\Excel as ExcelFormat;
use Maatwebsite\Excel\Facades\Excel;

class AdminClientExportController extends Controller
{
    public function listing(Request $request)
    {
        [$filters, $export] = $this->exportFor($request);
        $counts = User::role('Cliente')
            ->when(\Schema::hasTable('user_access_blocks'), fn ($q) => $q->whereDoesntHave('accessBlock'))
            ->selectRaw('COUNT(*) as total')
            ->selectRaw('COALESCE(SUM(CASE WHEN pay = 0 THEN 1 ELSE 0 END), 0) as unpaid')
            ->selectRaw('COALESCE(SUM(CASE WHEN pay = 1 THEN 1 ELSE 0 END), 0) as paid')
            ->selectRaw('COALESCE(SUM(CASE WHEN pay = 2 AND contrato = 1 THEN 1 ELSE 0 END), 0) as complete')
            ->first();
        $clients = $export->query()->paginate(25)->withQueryString();

        return response()->view('admin.client-exports', [
            'filters' => $filters, 'groups' => ClientRegistrationExport::GROUPS,
            'counts' => $counts, 'clients' => $clients,
            'export'=>$export,'columns'=>ClientRegistrationExport::availableColumns(),'fields'=>ClientRegistrationExport::fields(),
            'operators'=>ClientRegistrationExport::OPERATORS,'cosOptions'=>(new \App\Services\ClientExportCatalog)->options(),
        ])->header('Cache-Control', 'private, no-store');
    }

    public function download(Request $request)
    {
        [$filters, $export] = $this->exportFor($request);
        $filename = 'representados-'.$filters['group'].'-'.now()->format('Y-m-d-His');

        if ($filters['format'] === 'csv') {
            return response()->streamDownload(function () use ($export): void {
                $stream = fopen('php://output', 'w');
                fwrite($stream, "\xEF\xBB\xBF");
                fputcsv($stream, $export->headings(), ',', '"', '');
                foreach ($export->query()->lazyById(1000, 'users.id', 'id') as $client) {
                    fputcsv($stream, $export->csvRow($client), ',', '"', '');
                }
                fclose($stream);
            }, $filename.'.csv', ['Content-Type' => 'text/csv; charset=UTF-8', 'Cache-Control' => 'private, no-store']);
        }

        return Excel::download($export, $filename.'.xlsx', ExcelFormat::XLSX, ['Cache-Control' => 'private, no-store']);
    }

    private function exportFor(Request $request): array
    {
        // A broad/custom permission grant must not turn this into a general user export.
        abort_unless($request->user()?->hasRole('Administrador') && ! $request->user()->hasRole('Cliente'), 403);
        $filters = $request->validate([
            'group' => ['nullable', Rule::in(array_keys(ClientRegistrationExport::GROUPS))],
            'q' => ['nullable', 'string', 'max:200'],
            'format' => ['nullable', Rule::in(['xlsx', 'csv'])],
            'page' => ['nullable', 'integer', 'min:1'],
            'columns'=>['sometimes','array','min:1','max:100'],'columns.*'=>['required','string','distinct',Rule::in(array_keys(ClientRegistrationExport::availableColumns()))],
            'match'=>['nullable',Rule::in(['all','any'])],'rules'=>['nullable','array','max:15'],
            'rules.*.field'=>['required',Rule::in(array_keys(ClientRegistrationExport::fields()))],
            'rules.*.operator'=>['required',Rule::in(array_keys(ClientRegistrationExport::OPERATORS))],
            'rules.*.value'=>['nullable','string','max:500'],
            'cos_id'=>['nullable','integer','min:1'],'cos_step_id'=>['nullable','integer','min:1'],'cos_subphase_id'=>['nullable','integer','min:1'],
            'cos_missing'=>['nullable','boolean'],
        ]);
        foreach ($filters['rules']??[] as $index=>$rule) {
            $value=trim($rule['value']??''); $operator=$rule['operator']; $type=ClientRegistrationExport::type($rule['field']);
            $error=null;
            if (!in_array($operator,['empty','not_empty'],true)) {
                if ($value==='') $error='Escribe un valor para el filtro.';
                $values=in_array($operator,['between','in'],true)?array_map('trim',explode(',',$value)):[$value];
                if ($operator==='between' && count($values)!==2) $error='Indica dos valores separados por coma.';
                if ($type==='number' && collect($values)->contains(fn ($v)=>!is_numeric($v))) $error='Este campo necesita valores numéricos.';
                if ($type==='date' && collect($values)->contains(fn ($v)=>!\DateTimeImmutable::createFromFormat('!Y-m-d',$v) || \DateTimeImmutable::createFromFormat('!Y-m-d',$v)->format('Y-m-d')!==$v)) $error='Usa fechas en formato AAAA-MM-DD.';
                if ($type!=='text' && in_array($operator,['contains','not_contains'],true)) $error='Contiene solo se aplica a campos de texto.';
                if ($operator==='between' && count($values)===2 && ($type==='number'?(float)$values[0]>(float)$values[1]:strcmp($values[0],$values[1])>0)) $error='El límite inicial debe ser menor o igual al final.';
            }
            if ($error) throw \Illuminate\Validation\ValidationException::withMessages(['rules.'.$index.'.value'=>$error]);
        }
        $options=(new \App\Services\ClientExportCatalog)->options();
        foreach (['cos_id'=>'processes','cos_step_id'=>'steps','cos_subphase_id'=>'subphases'] as $key=>$collection) {
            if (!empty($filters[$key]) && !isset($options[$collection][$filters[$key]])) throw \Illuminate\Validation\ValidationException::withMessages([$key=>'Selecciona un estatus COS disponible.']);
        }
        $filters=array_merge(['group'=>'all','q'=>'','format'=>'xlsx','match'=>'all','rules'=>[],'columns'=>ClientRegistrationExport::DEFAULT_COLUMNS],$filters);
        unset($filters['page']); $filters['q']=trim($filters['q']);

        return [$filters, new ClientRegistrationExport($filters['group'], $filters['q'],$filters,$filters['columns'])];
    }
}
