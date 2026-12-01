<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\{DB, Schema};

return new class extends Migration {
    private const COLUMNS = ['crm_quote_payment_orders'=>'user_id','facturas'=>'id_cliente','compras'=>'id_user'];

    public function up(): void
    {
        foreach (self::COLUMNS as $table=>$column) $this->changeNullability($table,$column,true);
    }

    public function down(): void
    {
        foreach (self::COLUMNS as $table=>$column) {
            if (DB::table($table)->whereNull($column)->exists()) {
                throw new RuntimeException('Existen pagos o comprobantes sin cuenta. No se puede retirar su soporte sin perder el historial.');
            }
        }
        foreach (self::COLUMNS as $table=>$column) $this->changeNullability($table,$column,false);
    }

    private function changeNullability(string $table,string $column,bool $nullable): void
    {
        $definition=collect(Schema::getColumns($table))->firstWhere('name',$column);
        if ((bool)$definition['nullable']===$nullable) return;
        $method=match ($definition['type_name']) {
            'bigint'=>'bigInteger','int','integer'=>'integer',
            default=>throw new RuntimeException('Tipo de identificador no previsto en '.$table.'.'.$column),
        };
        Schema::table($table,function (Blueprint $blueprint) use ($column,$method,$definition,$nullable) {
            $blueprint->$method($column)->unsigned(str_contains($definition['type'],'unsigned'))->nullable($nullable)->change();
        });
    }
};
