<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\{DB, Schema, Validator};
use Illuminate\Validation\{Rule, ValidationException};

class AnalyticsQuery
{
    public const OPERATORS = ['eq', 'neq', 'contains', 'not_contains', 'gt', 'gte', 'lt', 'lte', 'between', 'in', 'empty', 'not_empty'];

    public function __construct(private AnalyticsCatalog $catalog) {}

    public function validate(array $input): array
    {
        $data = Validator::make($input, [
            'module' => ['required', 'string', Rule::in(array_keys(config('analytics.modules', [])))],
            'mode' => ['sometimes', Rule::in(['detail', 'summary'])],
            'columns' => ['sometimes', 'array', 'min:1', 'max:50'], 'columns.*' => ['required', 'string', 'distinct'],
            'filters' => ['sometimes', 'array', 'max:15'], 'filters.*.field' => ['required', 'string'],
            'filters.*.operator' => ['required', Rule::in(self::OPERATORS)], 'filters.*.value' => ['nullable', 'string', 'max:500'],
            'match' => ['sometimes', Rule::in(['all', 'any'])], 'group_by' => ['nullable', 'string'],
            'aggregate' => ['sometimes', Rule::in(['count', 'sum', 'avg', 'min', 'max'])], 'metric_field' => ['nullable', 'string'],
            'sort' => ['nullable', 'string'], 'direction' => ['sometimes', Rule::in(['asc', 'desc'])],
            'chart' => ['sometimes', Rule::in(['table', 'bar', 'donut', 'number'])],
        ])->validate();
        $module = $this->catalog->module($data['module']);
        $fields = $module['fields'];
        if (! $fields) $this->invalid('module', 'No hay campos disponibles en este módulo.');
        $data += ['mode' => 'detail', 'columns' => array_slice(array_keys($fields), 0, 6), 'filters' => [], 'match' => 'all',
            'group_by' => null, 'aggregate' => 'count', 'metric_field' => null, 'sort' => null, 'direction' => 'asc', 'chart' => 'table'];
        foreach ($data['columns'] as $field) $this->field($fields, $field, 'columns');
        if ($data['group_by'] !== null) $this->field($fields, $data['group_by'], 'group_by');
        if ($data['metric_field'] !== null) $this->field($fields, $data['metric_field'], 'metric_field');
        if ($data['sort'] !== null && ! in_array($data['sort'], $data['mode'] === 'summary' ? ['group', 'value'] : $data['columns'], true)) {
            $this->invalid('sort', 'Selecciona una columna visible para ordenar.');
        }
        if ($data['mode'] === 'summary' && $data['aggregate'] !== 'count'
            && (! $data['metric_field'] || $fields[$data['metric_field']]['type'] !== 'number')) {
            $this->invalid('metric_field', 'Selecciona un campo numérico para esta operación.');
        }
        foreach ($data['filters'] as $i => $filter) {
            $field = $this->field($fields, $filter['field'], "filters.$i.field");
            $op = $filter['operator'];
            if (in_array($op, ['empty', 'not_empty'], true)) continue;
            $value = trim($filter['value'] ?? '');
            if ($value === '') $this->invalid("filters.$i.value", 'Escribe un valor para el filtro.');
            $values = in_array($op, ['between', 'in'], true) ? array_map('trim', explode(',', $value)) : [$value];
            if ($op === 'between' && count($values) !== 2) $this->invalid("filters.$i.value", 'Indica dos límites separados por coma.');
            foreach ($values as $part) {
                if ($field['type'] === 'number' && (! is_numeric($part) || ! is_finite((float) $part))) $this->invalid("filters.$i.value", 'Utiliza un número válido.');
                if ($field['type'] === 'date') {
                    $date = \DateTimeImmutable::createFromFormat('!Y-m-d', $part);
                    if (! $date || $date->format('Y-m-d') !== $part) $this->invalid("filters.$i.value", 'Utiliza fechas en formato AAAA-MM-DD.');
                }
            }
            if ($field['type'] !== 'text' && in_array($op, ['contains', 'not_contains'], true)) $this->invalid("filters.$i.operator", 'Contiene se aplica a campos de texto.');
            if ($op === 'between' && ($field['type'] === 'number' ? (float) $values[0] > (float) $values[1] : strcmp($values[0], $values[1]) > 0)) {
                $this->invalid("filters.$i.value", 'El límite inicial debe ser menor o igual al final.');
            }
        }
        return $data;
    }

    public function base(array $definition): Builder
    {
        $module = $this->catalog->module($definition['module']);
        $query = DB::table($module['table'].' as r');
        if ($module['hasHubspotOwner']) $query->leftJoin('hubspot_owners as report_owner', 'report_owner.id', '=', 'r.hubspot_owner_id');
        if ($module['hasLocalOwner']) $query->leftJoin('users as report_advisor', 'report_advisor.id', '=', 'r.owner_id');
        if (Schema::hasColumn($module['table'], 'deleted_at')) $query->whereNull('r.deleted_at');
        if (in_array($module['scope'], ['clients', 'employees'], true)) {
            // A WHERE EXISTS avoids double-counting users with multiple roles.
            $method = $module['scope'] === 'clients' ? 'whereExists' : 'whereNotExists';
            $query->{$method}(fn (Builder $roles) => $roles->selectRaw('1')->from('model_has_roles as mr')
                ->join('roles as role', 'role.id', '=', 'mr.role_id')->whereColumn('mr.model_id', 'r.id')
                ->where('mr.model_type', (new User)->getMorphClass())->where('role.name', 'Cliente'));
        }
        if ($definition['filters']) $query->where(function (Builder $nested) use ($definition, $module) {
            foreach ($definition['filters'] as $filter) {
                $method = $definition['match'] === 'any' ? 'orWhere' : 'where';
                $nested->{$method}(fn (Builder $one) => $this->filter($one, $module['fields'][$filter['field']], $filter));
            }
        });
        return $query;
    }

    public function query(array $definition): Builder
    {
        $query = $this->base($definition);
        $fields = $this->catalog->module($definition['module'])['fields'];
        if ($definition['mode'] === 'summary') {
            if ($definition['group_by']) {
                $this->selectField($query, $fields[$definition['group_by']]['expression'], 'group');
                $query->groupBy($fields[$definition['group_by']]['expression']);
            }
            $function = strtoupper($definition['aggregate']);
            $expression = $definition['aggregate'] === 'count' ? '*' : $fields[$definition['metric_field']]['expression'];
            $wrapped = $expression === '*' ? '*' : $query->getGrammar()->wrap($expression);
            $query->selectRaw("$function($wrapped) as value");
            if ($definition['group_by']) $query->orderBy($definition['sort'] ?: 'value', $definition['direction']);
        } else {
            foreach ($definition['columns'] as $field) $this->selectField($query, $fields[$field]['expression'], $field);
            $query->orderBy($fields[$definition['sort'] ?: $definition['columns'][0]]['expression'], $definition['direction']);
            if (isset($fields['id']) && $definition['columns'][0] !== 'id') $query->orderBy('r.id');
        }
        return $query;
    }

    public function headers(array $definition): array
    {
        $fields = $this->catalog->module($definition['module'])['fields'];
        if ($definition['mode'] === 'summary') {
            $headers = $definition['group_by'] ? [['key' => 'group', 'label' => $fields[$definition['group_by']]['label'], 'type' => $fields[$definition['group_by']]['type']]] : [];
            $label = ['count' => 'Cantidad de registros', 'sum' => 'Suma', 'avg' => 'Promedio', 'min' => 'Mínimo', 'max' => 'Máximo'][$definition['aggregate']];
            $headers[] = ['key' => 'value', 'label' => $label.($definition['aggregate'] !== 'count' ? ' · '.$fields[$definition['metric_field']]['label'] : ''), 'type' => 'number'];
            return $headers;
        }
        return array_map(fn ($key) => array_intersect_key($fields[$key], array_flip(['key', 'label', 'type'])), $definition['columns']);
    }

    public function result(array $definition): array
    {
        $rows = $this->query($definition)->limit(201)->get();
        $total = $this->base($definition)->count();
        $metric = null;
        if ($definition['mode'] === 'summary') {
            $metric = $definition['aggregate'] === 'count' ? $total : $this->base($definition)->{$definition['aggregate']}(
                $this->catalog->module($definition['module'])['fields'][$definition['metric_field']]['expression']);
        }
        return ['headers' => $this->headers($definition), 'rows' => $rows->take(200)->map(fn ($row) => $this->row($row, $definition))->values()->all(),
            'total' => $total, 'metric_value' => $metric, 'truncated' => $rows->count() > 200, 'definition' => $definition];
    }

    public function row(object $row, array $definition): array
    {
        $values = (array) $row;
        if ($definition['group_by'] === 'owner_name' && array_key_exists('group', $values) && ($values['group'] === null || $values['group'] === '')) $values['group'] = 'Sin asignar';
        return $values;
    }

    private function selectField(Builder $query, mixed $expression, string $alias): void
    {
        $query->selectRaw($query->getGrammar()->wrap($expression).' as '.$query->getGrammar()->wrap($alias));
    }

    public static function csvCell(mixed $value): string
    {
        $text = (string) ($value ?? '');
        return preg_match('/^[\s\x00-\x1f]*[=+@-]/u', $text) ? "'".$text : $text;
    }

    private function filter(Builder $query, array $field, array $filter): void
    {
        $column = $field['expression']; $op = $filter['operator']; $value = trim($filter['value'] ?? '');
        $date = $field['type'] === 'date';
        if ($op === 'empty' || $op === 'not_empty') {
            if ($op === 'empty') { $query->whereNull($column); if ($field['type'] === 'text') $query->orWhere($column, ''); }
            else { $query->whereNotNull($column); if ($field['type'] === 'text') $query->where($column, '!=', ''); }
        } elseif (in_array($op, ['contains', 'not_contains'], true)) {
            $operator = $op === 'contains' ? 'LIKE' : 'NOT LIKE';
            $query->whereRaw($query->getGrammar()->wrap($column)." $operator ? ESCAPE '!'", ['%'.str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $value).'%']);
        } elseif ($op === 'between' || $op === 'in') {
            $values = array_map('trim', explode(',', $value));
            if ($date) $query->where(function (Builder $dates) use ($op, $values, $column) {
                if ($op === 'between') $dates->whereDate($column, '>=', $values[0])->whereDate($column, '<=', $values[1]);
                else foreach ($values as $v) $dates->orWhereDate($column, '=', $v);
            });
            elseif ($op === 'between') $query->whereBetween($column, $values);
            else $query->whereIn($column, $values);
        } else {
            $operator = ['eq' => '=', 'neq' => '!=', 'gt' => '>', 'gte' => '>=', 'lt' => '<', 'lte' => '<='][$op];
            $method = $date ? 'whereDate' : 'where';
            $query->{$method}($column, $operator, $value);
        }
    }

    private function field(array $fields, string $key, string $input): array
    {
        if (! isset($fields[$key])) $this->invalid($input, 'El campo seleccionado no está disponible para reportes.');
        return $fields[$key];
    }

    private function invalid(string $field, string $message): never
    {
        throw ValidationException::withMessages([$field => $message]);
    }
}
