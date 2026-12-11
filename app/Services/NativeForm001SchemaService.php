<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Support\Facades\Storage;
use RuntimeException;

class NativeForm001SchemaService
{
    public function formsFor(User $user): array
    {
        $available = app(HubspotService::class)->formulario001ForUser($user, false);
        $forms = [];
        foreach ($available['forms'] ?? [] as $definition) {
            $schema = $this->schema((string) $definition['form_id']);
            if (! $schema) continue;
            $fields=$this->fields($schema);
            $fixedValues=['email'=>(string)$user->email];
            $nationality=$fields['nacionalidad_solicitada']??null;
            if ($nationality) {
                $options=array_column($nationality['options']??[],'value');
                foreach ([(string)$user->servicio,(string)$definition['service'],(string)($nationality['defaultValue']??'')] as $candidate) {
                    if ($candidate!=='' && in_array($candidate,$options,true)) { $fixedValues['nacionalidad_solicitada']=$candidate; break; }
                }
            }
            $forms[] = [
                'form_id' => $definition['form_id'],
                'title' => $definition['title'],
                'service' => $definition['service'],
                'schema' => $schema,
                'schema_hash' => hash('sha256', json_encode(['schema'=>$schema,'fixed_values'=>$fixedValues], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)),
                'fields' => $fields,
                'fixed_values' => $fixedValues,
            ];
        }
        return $forms;
    }

    public function schema(string $formId): ?array
    {
        if (! preg_match('/^[a-f0-9-]{36}$/i', $formId)) return null;
        $path = resource_path('form001/'.$formId.'.json');
        if (! is_file($path)) return null;
        $json = json_decode(file_get_contents($path), true);
        return is_array($json['form'] ?? null) ? $json['form'] : null;
    }

    public function fields(array $schema): array
    {
        $result = [];
        $walk = function (array $fields) use (&$walk, &$result): void {
            foreach ($fields as $field) {
                if (! is_array($field) || empty($field['name'])) continue;
                $result[$field['name']] = $field;
                foreach ($field['dependentFieldFilters'] ?? [] as $dependency) {
                    $child = $dependency['dependentFormField'] ?? null;
                    if (is_array($child)) $walk([$child]);
                }
            }
        };
        foreach ($schema['formFieldGroups'] ?? [] as $group) $walk($group['fields'] ?? []);
        return $result;
    }

    public function visibleFields(array $fields, array $values, array $fixedValues=[]): array
    {
        $values=array_replace($values,$fixedValues);
        $dependencies = [];
        foreach ($fields as $parentName => $parent) {
            foreach ($parent['dependentFieldFilters'] ?? [] as $dep) {
                $childName = $dep['dependentFormField']['name'] ?? null;
                if ($childName) $dependencies[$childName][] = ['parent' => $parentName, 'definition' => $dep];
            }
        }
        $cache = [];
        $isVisible = function (string $name, array $seen = []) use (&$isVisible, &$cache, $fields, $dependencies, $values,$fixedValues): bool {
            if (array_key_exists($name, $cache)) return $cache[$name];
            if (isset($seen[$name]) || ! isset($fields[$name]) || (!empty($fields[$name]['hidden']) && !array_key_exists($name,$fixedValues))) return $cache[$name] = false;
            $seen[$name] = true;
            if (empty($dependencies[$name])) return $cache[$name] = true;
            foreach ($dependencies[$name] as $dependency) {
                $parentName = $dependency['parent'];
                $definition = $dependency['definition'];
                if (($definition['formFieldAction'] ?? 'DISPLAY') !== 'DISPLAY' || ! $isVisible($parentName, $seen)) continue;
                $accepted = [];
                foreach ($definition['filters'] ?? [] as $filter) $accepted = array_merge($accepted, $filter['strValues'] ?? []);
                $actual = $values[$parentName] ?? null;
                $actual = is_array($actual) ? $actual : [$actual];
                if (array_intersect(array_map('strval', $actual), array_map('strval', $accepted))) return $cache[$name] = true;
            }
            return $cache[$name] = false;
        };
        $visible = [];
        foreach ($fields as $name => $field) if ($isVisible($name) && empty($field['hidden'])) $visible[$name] = $field;
        return $visible;
    }

    public function validateValues(array $fields, array $input, array $uploads, array $fixedValues=[]): array
    {
        foreach ($input as $name=>$value) {
            if (is_array($value) && (!isset($fields[$name]) || ($fields[$name]['fieldType']??'')!=='checkbox' || !array_is_list($value)
                || count($value)>100 || count(array_filter($value,'is_string'))!==count($value))) {
                throw new RuntimeException('El formulario contiene un valor no permitido.');
            }
        }
        $values = array_replace($input,$fixedValues);
        $visible = $this->visibleFields($fields, $values,$fixedValues);
        foreach (array_keys($input) as $name) {
            if (! isset($fields[$name]) || ! isset($visible[$name]) || ! empty($fields[$name]['hidden']) || ($fields[$name]['fieldType'] ?? '') === 'file') {
                throw new RuntimeException('El formulario contiene un campo no permitido.');
            }
        }
        foreach (array_keys($uploads) as $name) {
            if (! isset($fields[$name], $visible[$name]) || ($fields[$name]['fieldType'] ?? '') !== 'file') throw new RuntimeException('El formulario contiene un archivo no permitido.');
        }
        $clean = [];
        foreach ($visible as $name => $field) {
            if (($field['fieldType'] ?? '') === 'file') {
                if (! empty($field['required']) && empty($uploads[$name])) throw new RuntimeException('Debes adjuntar: '.$this->plainLabel($field));
                continue;
            }
            $value = $input[$name] ?? null;
            if (! empty($field['required']) && ($value === null || $value === '' || $value === [])) throw new RuntimeException('Completa: '.$this->plainLabel($field));
            if ($value === null || $value === '' || $value === []) continue;
            if (in_array($field['fieldType'] ?? '', ['select', 'radio', 'checkbox', 'booleancheckbox'], true)) {
                if (($field['fieldType'] ?? '') === 'checkbox' && ! is_array($value)) throw new RuntimeException('Selecciona una opción válida para: '.$this->plainLabel($field));
                if (($field['fieldType'] ?? '') !== 'checkbox' && is_array($value)) throw new RuntimeException('Valor inválido.');
                $options = array_map(fn ($option) => (string) ($option['value'] ?? ''), $field['options'] ?? []);
                foreach ((array) $value as $item) if (! in_array((string) $item, $options, true)) throw new RuntimeException('Selecciona una opción válida para: '.$this->plainLabel($field));
                if (in_array($field['fieldType'], ['select', 'radio', 'booleancheckbox'], true) && is_array($value)) throw new RuntimeException('Valor inválido.');
            } elseif (($field['fieldType'] ?? '') === 'date') {
                if (! is_string($value) || ! preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) || ! checkdate((int) substr($value, 5, 2), (int) substr($value, 8, 2), (int) substr($value, 0, 4))) throw new RuntimeException('Ingresa una fecha válida para: '.$this->plainLabel($field));
            } elseif (($field['fieldType'] ?? '') === 'number') {
                if (! is_numeric($value) || (isset($field['validation']['min']) && $value < $field['validation']['min']) || (isset($field['validation']['max']) && $value > $field['validation']['max'])) throw new RuntimeException('Ingresa un número válido para: '.$this->plainLabel($field));
            } elseif (! is_string($value) || mb_strlen($value) > 5000) throw new RuntimeException('Valor inválido para: '.$this->plainLabel($field));
            $clean[$name] = $value;
        }
        return array_replace($clean,array_intersect_key($fixedValues,$fields));
    }

    public function plainLabel(array $field): string
    {
        return trim(strip_tags(html_entity_decode((string) ($field['label'] ?? $field['name'] ?? 'Campo'), ENT_QUOTES | ENT_HTML5, 'UTF-8')));
    }
}
