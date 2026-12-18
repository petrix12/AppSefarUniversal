<?php

namespace App\Exports;

use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Maatwebsite\Excel\Concerns\FromQuery;
use Maatwebsite\Excel\Concerns\WithColumnWidths;
use Maatwebsite\Excel\Concerns\WithCustomValueBinder;
use Maatwebsite\Excel\Concerns\WithHeadings;
use Maatwebsite\Excel\Concerns\WithMapping;
use Maatwebsite\Excel\Concerns\WithStyles;
use PhpOffice\PhpSpreadsheet\Cell\StringValueBinder;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use Illuminate\Support\Facades\Schema;
use App\Services\ClientExportCatalog;

class ClientRegistrationExport extends StringValueBinder implements FromQuery, WithMapping, WithHeadings, WithCustomValueBinder, WithColumnWidths, WithStyles
{
    public const GROUPS = [
        'all' => 'Todos los representados',
        'unpaid' => 'Sin pago de registro (PAY=0)',
        'paid' => 'Registro pagado (PAY=1)',
        'complete' => 'Información y contrato completos (PAY=2, CONTRATO=1)',
    ];

    public const COLUMNS=['id'=>'ID','name'=>'Nombre de cuenta','nombres'=>'Nombres','apellidos'=>'Apellidos','email'=>'Correo','phone'=>'Teléfono',
        'passport'=>'Pasaporte / documento','servicio'=>'Servicio','pay'=>'PAY','contrato'=>'CONTRATO','registration_status'=>'Estado del registro','created_at'=>'Fecha de registro',
        'email_2'=>'Correo secundario','date_of_birth'=>'Fecha de nacimiento','genero'=>'Género','pais_de_nacimiento'=>'País de nacimiento',
        'ciudad_de_nacimiento'=>'Ciudad de nacimiento','referido_por'=>'Referido por','owner_id'=>'ID vendedor','owner_name'=>'Vendedor asignado',
        'cos_process'=>'Proceso COS','cos_phase'=>'Fase COS','cos_status'=>'Estatus COS',
        'pais_de_residencia'=>'País de residencia','city'=>'Ciudad de residencia','address'=>'Dirección','metodo_pago_preferido'=>'Método de pago preferido'];
    public const DEFAULT_COLUMNS=['id','name','nombres','apellidos','email','phone','passport','servicio','pay','contrato','registration_status','created_at'];
    public const OPERATORS=['contains'=>'Contiene','not_contains'=>'No contiene','eq'=>'Es igual a','neq'=>'Es distinto de','in'=>'Es uno de',
        'empty'=>'Está vacío','not_empty'=>'Tiene valor','gte'=>'Mayor o igual a','lte'=>'Menor o igual a','between'=>'Entre'];
    private ClientExportCatalog $catalog;
    private array $labels;
    public readonly array $columns;
    public function __construct(public readonly string $group = 'all', public readonly string $search = '', public readonly array $filters=[], ?array $columns=null)
    {
        $this->columns=$columns ?? self::DEFAULT_COLUMNS;
        $this->catalog=new ClientExportCatalog;
        $this->labels=self::availableColumns();
    }
    public static function availableColumns(): array
    {
        $existing=Schema::getColumnListing('users');
        $columns=array_filter(self::COLUMNS,fn ($key)=>in_array($key,$existing,true) || in_array($key,['registration_status','cos_process','cos_phase','cos_status'],true)
            || ($key==='owner_name' && in_array('owner_id',$existing,true)),ARRAY_FILTER_USE_KEY);
        if (Schema::hasTable('custom_field_definitions')) foreach (\App\Models\CustomFieldDefinition::forEntity('client')->where('is_active',true)->orderBy('sort_order')->get() as $field) $columns['custom.'.$field->key]='CRM · '.$field->label;
        return $columns;
    }
    public static function fields(): array
    {
        return array_diff_key(self::availableColumns(),array_flip(['registration_status','cos_process','cos_phase','cos_status']));
    }
    public static function type(string $field): string {
        if (str_starts_with($field,'custom.')) {
            $type=\App\Models\CustomFieldDefinition::forEntity('client')->where('key',substr($field,7))->value('data_type');
            return in_array($type,['number','decimal','boolean'],true)?'number':(in_array($type,['date','datetime'],true)?'date':'text');
        }
        return in_array($field,['id','pay','contrato','owner_id'],true)?'number':(in_array($field,['created_at','date_of_birth'],true)?'date':'text');
    }

    public function query(): Builder
    {
        $existing=Schema::getColumnListing('users');
        $fields=array_intersect(array_keys(self::COLUMNS),$existing);
        if (in_array('arraycos',$existing,true)) $fields[]='arraycos';
        $query = User::role('Cliente')->select(array_map(fn ($f)=>'users.'.$f,$fields));
        if (in_array('owner_id',$existing,true)) $query->with('owner:id,name');
        if (Schema::hasTable('custom_field_values') && collect($this->columns)->contains(fn ($key)=>str_starts_with($key,'custom.'))) $query->with('customFieldValues.definition');
        if (Schema::hasTable('cos_status_states')) $query->selectSub(\DB::table('cos_status_states')->select('statuses')->whereColumn('user_id','users.id')->limit(1),'export_cos_statuses');
        if (\Schema::hasTable('user_access_blocks')) {
            $query->whereDoesntHave('accessBlock');
        }

        match ($this->group) {
            'unpaid' => $query->where('pay', 0),
            'paid' => $query->where('pay', 1),
            'complete' => $query->where('pay', 2)->where('contrato', 1),
            default => null,
        };

        foreach (preg_split('/\s+/u', trim($this->search), -1, PREG_SPLIT_NO_EMPTY) ?: [] as $term) {
            $query->where(function (Builder $query) use ($term): void {
                foreach (['name', 'nombres', 'apellidos', 'email', 'phone', 'passport'] as $field) {
                    $query->orWhere($field, 'like', '%'.$term.'%');
                }
            });
        }

        if (!empty($this->filters['rules'])) $query->where(function ($combined) {
            foreach ($this->filters['rules'] as $rule) {
                $method=($this->filters['match']??'all')==='any'?'orWhere':'where';
                $combined->$method(fn ($single)=>$this->applyRule($single,$rule));
            }
        });
        $this->catalog->constrain($query,$this->filters);

        return $query->orderBy('users.id');
    }

    public function headings(): array
    {
        return array_map(fn ($key)=>$this->labels[$key],$this->columns);
    }

    public function map($client): array
    {
        $statuses=null;
        return array_map(function ($key) use ($client,&$statuses) {
            if (str_starts_with($key,'custom.')) {
                $value=$client->customFieldValues->first(fn ($v)=>$v->definition?->key===substr($key,7))?->decoded_value;
                return is_array($value)?json_encode($value,JSON_UNESCAPED_UNICODE):(is_bool($value)?(int)$value:$value);
            }
            if (str_starts_with($key,'cos_')) {
                $statuses??=$this->catalog->statuses($client);
                $name=['cos_process'=>'process_name','cos_phase'=>'phase_name','cos_status'=>'status_name'][$key];
                return collect($statuses)->map(fn ($s)=>($s['process_name']??'').' — '.($s[$name]??''))->unique()->implode(' | ');
            }
            return match ($key) {
                'registration_status'=>self::registrationStatus($client),'contrato'=>$client->getRawOriginal('contrato'),
                'created_at'=>$client->created_at?->format('Y-m-d H:i:s'),'owner_name'=>$client->owner?->name,
                default=>$client->getAttribute($key),
            };
        },$this->columns);
    }

    public function csvRow(User $client): array
    {
        return array_map(static fn ($value) => is_string($value) && preg_match('/^[\s\x{FEFF}]*[=+\-@]/u', $value)
            ? "'".$value : $value, $this->map($client));
    }

    public static function registrationStatus(User $client): string
    {
        if ($client->pay === null) {
            return 'Sin estado de pago';
        }

        return match ((int) $client->pay) {
            0 => 'Sin pago de registro',
            1 => 'Registro pagado, información pendiente',
            2 => $client->contrato ? 'Información y contrato completos' : 'Información completa, contrato pendiente',
            default => 'Otro estado (PAY='.$client->pay.')',
        };
    }

    public function columnWidths(): array
    {
        $widths=[];
        foreach ($this->columns as $index=>$key) $widths[Coordinate::stringFromColumnIndex($index+1)]=match($key){'id','pay','contrato','owner_id'=>12,'email','email_2'=>38,'registration_status','cos_status','cos_process'=>48,default=>28};
        return $widths;
    }
    private function applyRule($query, array $rule): void
    {
        $field=$rule['field']; $operator=$rule['operator']; $value=$rule['value']??'';
        if (!array_key_exists($field,self::fields()) || !array_key_exists($operator,self::OPERATORS)) throw new \InvalidArgumentException('Filtro no permitido.');
        if (str_starts_with($field,'custom.')) {
            $definition=\App\Models\CustomFieldDefinition::forEntity('client')->where('key',substr($field,7))->firstOrFail();
            if ($operator==='empty') {
                $query->whereDoesntHave('customFieldValues',fn ($q)=>$q->where('custom_field_definition_id',$definition->id)->whereNotNull('value_text')->where('value_text','!=' ,''));return;
            }
            $type=self::type($field);
            $column=$definition->data_type==='boolean'
                ? \DB::raw("CAST(CASE WHEN custom_field_values.value_text = 'true' THEN 1 WHEN custom_field_values.value_text = 'false' THEN 0 ELSE custom_field_values.value_text END AS DECIMAL(30,8))")
                : ($type==='number'?\DB::raw('CAST(custom_field_values.value_text AS DECIMAL(30,8))'):'custom_field_values.value_text');
            $query->whereHas('customFieldValues',fn ($q)=>$q->where('custom_field_definition_id',$definition->id)
                ->where(fn ($q)=>$this->condition($q,$column,$operator,$value,$type)));
            return;
        }
        if ($field==='owner_name') {
            if ($operator==='empty') { $query->whereDoesntHave('owner'); return; }
            if ($operator==='not_empty') { $query->whereHas('owner'); return; }
            $query->whereHas('owner',fn ($q)=>$this->condition($q,'name',$operator,$value,'text')); return;
        }
        $this->condition($query,'users.'.$field,$operator,$value,self::type($field));
    }
    private function condition($query,$field,string $operator,string $value,string $type): void
    {
        if ($operator==='empty') { $query->where(fn ($q)=>$q->whereNull($field)->when($type==='text',fn ($q)=>$q->orWhere($field,''))); return; }
        if ($operator==='not_empty') { $query->whereNotNull($field)->when($type==='text',fn ($q)=>$q->where($field,'!=' ,'')); return; }
        if ($operator==='in') { $query->whereIn($field,array_map('trim',explode(',',$value))); return; }
        if ($operator==='between') { [$start,$end]=array_map('trim',explode(',',$value));
            if ($type==='date') { $query->whereDate($field,'>=',$start)->whereDate($field,'<=',$end); return; }
            $query->whereBetween($field,[$start,$end]); return;
        }
        $sqlOperator=match($operator){'contains'=>'like','not_contains'=>'not like','eq'=>'=','neq'=>'!=','gte'=>'>=','lte'=>'<='};
        if (in_array($operator,['contains','not_contains'],true)) $value='%'.addcslashes($value,'%_\\').'%';
        if ($type==='date') $query->whereDate($field,$sqlOperator,$value); else $query->where($field,$sqlOperator,$value);
    }

    public function styles(Worksheet $sheet): array
    {
        $sheet->freezePane('A2');
        $sheet->setAutoFilter($sheet->calculateWorksheetDimension());

        return [1 => ['font' => ['bold' => true]]];
    }
}
