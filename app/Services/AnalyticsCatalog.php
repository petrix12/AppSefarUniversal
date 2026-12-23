<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\{DB, Schema};
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class AnalyticsCatalog
{
    private array $resolved = [];

    public static function allowed(User $user): bool
    {
        return ! $user->hasRole('Cliente') && ($user->hasRole('Administrador') || $user->isSuperadmin());
    }

    public static function sensitive(string $name): bool
    {
        return (bool) preg_match('/password|passwd|secret|token|credential|two_factor|recovery|payload|headers|raw_|exception|trace|last_error|error_message|error_detail|diagnostic|(^|_)error$|(^|_)raw($|_)|signature|hash|attachment|storage|file|url|link|body|html|config|setting|bank_account|iban|swift|cvv|card_number|arraycos|properties|metadata|response|request|content|path|ruta|contenido|cuerpo|session|cookie|auth|api.?key|access.?key|(^|_)key($|_)/i', $name);
    }

    public function modules(): array
    {
        $modules = [];
        foreach (config('analytics.modules', []) as $key => $config) {
            if (($config['superadmin'] ?? false) && ! request()->user()?->isSuperadmin()) continue;
            $model = new $config['model'];
            if ($model instanceof Model && Schema::hasTable($model->getTable())) {
                $modules[] = ['key' => $key, 'label' => $config['label']];
            }
        }
        return $modules;
    }

    public function module(string $key): array
    {
        if (isset($this->resolved[$key])) return $this->resolved[$key];
        $config = config('analytics.modules.'.$key);
        if (! is_array($config)) $this->invalid('module', 'Selecciona un módulo disponible.');
        abort_if(($config['superadmin'] ?? false) && ! request()->user()?->isSuperadmin(), 403);
        $model = new $config['model'];
        $table = $model->getTable();
        if (! Schema::hasTable($table)) $this->invalid('module', 'Este módulo aún no tiene datos instalados.');
        $fields = [];
        foreach (Schema::getColumns($table) as $column) {
            $name = $column['name'];
            $type = strtolower($column['type_name']);
            $cast = $model->getCasts()[$name] ?? '';
            if (isset($config['allowed_fields']) && ! in_array($name, $config['allowed_fields'], true)) continue;
            if (! preg_match('/^[a-zA-Z_][a-zA-Z0-9_]*$/D', $name) || self::sensitive($name)
                || in_array($name, $model->getHidden(), true) || preg_match('/json|blob|binary|geometry|point/', $type)
                || preg_match('/encrypted|array|object|collection/', is_string($cast) ? $cast : '')) continue;
            $fields[$name] = ['key' => $name, 'label' => $this->label($name), 'type' => $this->type($type), 'expression' => 'r.'.$name];
        }
        if ($key === 'owner_portfolio') {
            $count = \App\Models\User::clients();
            $count->where(function ($owned) {
                if (Schema::hasColumn('users', 'owner_id')) $owned->whereColumn('users.owner_id', 'r.id');
                else $owned->whereRaw('1 = 0');
                if (Schema::hasColumn('users', 'hubspot_owner_id') && Schema::hasTable('hubspot_owner_user')) {
                    $owned->orWhere(function ($remote) {
                        if (Schema::hasColumn('users', 'owner_id')) $remote->whereNull('users.owner_id');
                        $remote->whereExists(fn ($link) => $link->selectRaw('1')->from('hubspot_owner_user as portfolio_link')
                            ->whereColumn('portfolio_link.user_id', 'r.id')->whereColumn('portfolio_link.hubspot_owner_id', 'users.hubspot_owner_id'));
                    });
                }
            });
            $fields['client_count'] = ['key' => 'client_count', 'label' => 'Clientes asignados', 'type' => 'number', 'expression' => DB::raw('('.$count->selectRaw('COUNT(*)')->toRawSql().')')];
            $label = DB::connection()->getDriverName() === 'sqlite' ? "r.name || ' · #' || r.id" : "CONCAT(r.name, ' · #', r.id)";
            $fields['owner_name'] = ['key' => 'owner_name', 'label' => 'Propietario', 'type' => 'text', 'expression' => DB::raw($label)];
        }
        $hasLocalOwner = $key === 'clients' && isset($fields['owner_id']);
        $hasHubspotOwner = $key === 'clients' && isset($fields['hubspot_owner_id']) && Schema::hasTable('hubspot_owners');
        $hasOwner = $hasLocalOwner || $hasHubspotOwner;
        if ($hasOwner) {
            $concat = fn ($name, $id) => DB::connection()->getDriverName() === 'sqlite'
                ? "COALESCE($name, 'Sin nombre') || ' · #' || $id" : "CONCAT(COALESCE($name, 'Sin nombre'), ' · #', $id)";
            $expression = 'CASE';
            if ($hasLocalOwner) $expression .= ' WHEN report_advisor.id IS NOT NULL THEN '.$concat('report_advisor.name', 'report_advisor.id');
            if ($hasHubspotOwner) $expression .= ' WHEN report_owner.id IS NOT NULL THEN '.$concat('report_owner.name', 'report_owner.id');
            $expression .= ' ELSE NULL END';
            $fields['owner_name'] = ['key' => 'owner_name', 'label' => 'Propietario', 'type' => 'text', 'expression' => DB::raw($expression)];
        }
        if ($key === 'clients' && Schema::hasTable('custom_field_definitions') && Schema::hasTable('custom_field_values')) {
            foreach (\App\Models\CustomFieldDefinition::where('entity_type', 'client')->where('is_active', true)->get() as $definition) {
                if (self::sensitive((string) $definition->key) || self::sensitive((string) $definition->label)
                    || in_array($definition->data_type, ['json', 'multiselect', 'url'], true)) continue;
                $id = (int) $definition->id;
                $value = DB::connection()->getDriverName() === 'sqlite' ? "json_extract(cf.value, '$')" : "JSON_UNQUOTE(JSON_EXTRACT(cf.value, '$'))";
                if (in_array($definition->data_type, ['number', 'decimal'], true)) $value = "CAST($value AS DECIMAL(24,6))";
                if ($definition->data_type === 'boolean') $value = "CASE WHEN $value IS NULL THEN NULL WHEN $value IN ('true', '1', 1) THEN 1 ELSE 0 END";
                $fields['custom_'.$id] = ['key' => 'custom_'.$id, 'label' => 'Personalizado: '.$definition->label,
                    'type' => in_array($definition->data_type, ['number', 'decimal', 'boolean'], true) ? 'number' : (in_array($definition->data_type, ['date', 'datetime'], true) ? 'date' : 'text'),
                    'expression' => DB::raw("(select $value from custom_field_values cf where cf.entity_type = 'client' and cf.entity_id = r.id and cf.custom_field_definition_id = $id limit 1)")];
            }
        }
        $config += ['scope' => null];
        return $this->resolved[$key] = $config + compact('table', 'fields', 'hasOwner', 'hasLocalOwner', 'hasHubspotOwner');
    }

    public function publicModule(string $key): array
    {
        $module = $this->module($key);
        return ['key' => $key, 'label' => $module['label'], 'fields' => array_values(array_map(
            fn ($field) => array_diff_key($field, ['expression' => true]), $module['fields']))];
    }

    private function type(string $type): string
    {
        if (preg_match('/int|decimal|float|double|numeric|real|bool/', $type)) return 'number';
        return preg_match('/date|time/', $type) ? 'date' : 'text';
    }

    private function label(string $field): string
    {
        return [
            'id' => 'ID', 'name' => 'Nombre', 'nombres' => 'Nombres', 'apellidos' => 'Apellidos', 'email' => 'Correo',
            'phone' => 'Teléfono', 'passport' => 'Pasaporte', 'created_at' => 'Fecha de creación', 'updated_at' => 'Última actualización',
            'hubspot_owner_id' => 'ID del propietario en HubSpot', 'owner_id' => 'ID del propietario en la app', 'is_superadmin' => 'Superadministrador',
            'active' => 'Activo', 'servicio' => 'Servicio', 'status' => 'Estado', 'estado' => 'Estado',
            'amount' => 'Importe', 'monto' => 'Importe', 'total' => 'Total', 'currency' => 'Moneda', 'title' => 'Título',
            'pagado' => 'Pagado', 'paid_at' => 'Fecha de pago', 'user_id' => 'ID del usuario', 'client_id' => 'ID del representado',
            'customer_user_id' => 'ID del representado', 'assigned_to_user_id' => 'ID del responsable', 'description' => 'Descripción',
        ][$field] ?? Str::headline($field);
    }

    private function invalid(string $field, string $message): never
    {
        throw ValidationException::withMessages([$field => $message]);
    }
}
