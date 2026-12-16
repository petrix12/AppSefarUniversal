<?php

namespace App\Services;

use App\Models\Setting;
use App\Models\User;
use Illuminate\Support\Facades\{DB, Gate, Route, Schema};
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/** Applies presentation overrides to the code-owned navigation catalogue. */
class NavigationLayout
{
    public const SETTING = 'navigation.layout.v1';
    public const UNCATEGORIZED = 'group:uncategorized';

    public function ready(): bool
    {
        return Schema::hasTable('settings');
    }

    public function stored(): array
    {
        if (! $this->ready()) return ['revision' => 0, 'items' => []];
        $value = json_decode((string) Setting::get(self::SETTING, ''), true);
        return is_array($value) ? $value : ['revision' => 0, 'items' => []];
    }

    public function catalog(): array
    {
        $nodes = [];
        $walk = function (array $items, ?string $parent = null, array $gates = []) use (&$walk, &$nodes): void {
            foreach ($items as $position => $item) {
                if (! is_array($item) || isset($item['type']) || ! empty($item['topnav']) || ! empty($item['topnav_right'])) continue;
                // The client portal has its own fixed navigation and is never reorganized here.
                if (($item['can'] ?? null) === 'cliente') continue;
                $group = isset($item['submenu']);
                if (! $group && ! isset($item['route']) && ! isset($item['url'])) continue;
                $destination = $item['route'] ?? $item['url'] ?? null;
                $id = $group ? 'group:'.($item['key'] ?? $item['id'] ?? substr(hash('sha256', $parent.'|'.($item['text'] ?? '').'|'.$position), 0, 20))
                    : 'link:'.hash('sha256', json_encode([isset($item['route']) ? 'route' : 'url', $destination]));
                $constraints = $gates;
                if (! empty($item['can'])) $constraints[] = ['abilities' => $item['can'], 'model' => $item['model'] ?? []];
                $original = $item;
                unset($original['submenu']);
                $nodes[$id] = ['id' => $id, 'text' => $item['text'] ?? '', 'parent' => $parent,
                    'position' => $position, 'group' => $group, 'roles' => null, 'hidden' => false, 'original' => $original, 'gates' => $constraints,
                    'destination' => $group ? null : (is_array($destination) ? json_encode($destination) : $destination)];
                if ($group) $walk($item['submenu'], $id, $constraints);
            }
        };
        $walk(config('adminlte.menu', []));
        $known = [];
        foreach ($nodes as $node) {
            $item = $node['original'];
            if (isset($item['route'])) $known[is_array($item['route']) ? $item['route'][0] : $item['route']] = true;
            elseif (isset($item['url']) && is_string($item['url']) && ! Str::startsWith($item['url'], ['http:', 'https:'])) {
                try { $known[Route::getRoutes()->match(\Illuminate\Http\Request::create('/'.ltrim($item['url'], '/')))->getName() ?? ''] = true; }
                catch (\Symfony\Component\HttpKernel\Exception\HttpExceptionInterface) { /* Legacy menu destination. */ }
            }
        }
        $nodes[self::UNCATEGORIZED] = ['id' => self::UNCATEGORIZED, 'text' => 'Sin catalogar', 'parent' => null,
            'position' => 9999, 'group' => true, 'roles' => null, 'hidden' => false, 'original' => ['text' => 'Sin catalogar', 'icon' => 'fas fa-fw fa-inbox', 'can' => 'administrador'],
            'gates' => [['abilities' => 'administrador', 'model' => []]], 'destination' => null];
        foreach (Route::getRoutes() as $route) {
            $name = $route->getName();
            if (! $this->navigable($route) || isset($known[$name])) continue;
            $id = 'link:'.hash('sha256', json_encode(['route', $name]));
            $nodes[$id] = ['id' => $id, 'text' => $route->defaults['navigation_title'] ?? Str::headline(str_replace('.', ' ', $name)), 'parent' => self::UNCATEGORIZED,
                'position' => count($nodes), 'group' => false, 'roles' => null, 'hidden' => false, 'original' => ['text' => $name, 'route' => $name, 'icon' => 'far fa-fw fa-circle', 'can' => 'administrador'],
                'gates' => [['abilities' => 'administrador', 'model' => []]], 'destination' => $name];
        }
        return $nodes;
    }

    private function navigable(\Illuminate\Routing\Route $route): bool
    {
        $name = $route->getName();
        if (! $name || ! in_array('GET', $route->methods(), true) || str_contains($route->uri(), '{')) return false;
        if (! collect($route->gatherMiddleware())->contains(fn ($middleware) => $middleware === 'auth' || str_starts_with($middleware, 'auth:'))) return false;
        // Only screen routes, never callback URLs, downloads, polls or GET actions.
        $method = Str::afterLast($route->getActionName(), '@');
        return in_array($method, ['index', 'listing', 'create', 'show', 'edit'], true)
            && ! preg_match('/(?:^|[.\/_-])(api|callback|oauth|download|export|import|search|poll|sync|logout|redirect|token|stream|feed|lookup)(?:$|[.\/_-])/i', $name.' '.$route->uri());
    }

    public function effective(?array $stored = null): array
    {
        $nodes = $this->catalog();
        foreach (($stored ?? $this->stored())['items'] ?? [] as $override) {
            $id = $override['id'] ?? '';
            if (! isset($nodes[$id])) continue;
            $parent = $override['parent'] ?? null;
            if ($parent !== null && (! isset($nodes[$parent]) || ! $nodes[$parent]['group'])) continue;
            $nodes[$id]['roles'] = isset($override['roles']) && is_array($override['roles']) ? array_values(array_unique(array_map('intval', $override['roles']))) : null;
            $nodes[$id]['hidden'] = (bool) ($override['hidden'] ?? false);
            $nodes[$id]['parent'] = $parent;
            $nodes[$id]['position'] = (int) ($override['position'] ?? $nodes[$id]['position']);
            if ($id !== self::UNCATEGORIZED) $nodes[$id]['text'] = (string) ($override['text'] ?? $nodes[$id]['text']);
        }
        return $nodes;
    }

    public function save(array $items, int $revision, User $actor): void
    {
        abort_unless($this->ready(), 503, 'La configuración del menú todavía no está disponible.');
        $catalog = $this->catalog();
        $ids = [];
        foreach ($items as $item) {
            $id = $item['id'];
            if (! isset($catalog[$id]) || isset($ids[$id])) throw ValidationException::withMessages(['items' => 'Hay botones desconocidos o repetidos. Recarga el editor.']);
            $ids[$id] = true;
            if ($id === self::UNCATEGORIZED && ($item['parent'] !== null || $item['text'] !== 'Sin catalogar')) throw ValidationException::withMessages(['items' => 'La sección Sin catalogar debe conservar su nombre y permanecer en el nivel principal.']);
            if ($item['parent'] !== null && (! isset($catalog[$item['parent']]) || ! $catalog[$item['parent']]['group'])) throw ValidationException::withMessages(['items' => 'Selecciona una categoría válida.']);
        }
        $currentNodes = $this->effective();
        if (! $actor->isSuperadmin()) {
            foreach ($items as &$item) {
                $item['hidden'] = $currentNodes[$item['id']]['hidden'] ?? false;
            }
            unset($item);
        }
        $effective = $this->effective(['items' => $items]);
        foreach ($effective as $id => $node) {
            $seen = [$id => true];
            $parent = $node['parent'];
            $depth = 0;
            while ($parent !== null) {
                if (isset($seen[$parent]) || ++$depth > 5) throw ValidationException::withMessages(['items' => 'No se puede colocar una categoría dentro de sí misma ni superar cinco niveles.']);
                $seen[$parent] = true;
                $parent = $effective[$parent]['parent'];
            }
        }
        if (! $actor->isSuperadmin()) {
            foreach ($effective as $id => $node) {
                if ($this->isEffectivelyHidden($currentNodes, $id) !== $this->isEffectivelyHidden($effective, $id)) {
                    abort(403, 'Solo un superadministrador puede cambiar qué elementos del menú se muestran.');
                }
            }
        }
        DB::transaction(function () use ($items, $revision, $actor): void {
            Setting::query()->insertOrIgnore(['key' => self::SETTING, 'value' => json_encode(['revision' => 0, 'items' => []]), 'created_at' => now(), 'updated_at' => now()]);
            $row = Setting::where('key', self::SETTING)->lockForUpdate()->firstOrFail();
            $current = json_decode($row->value, true);
            if ((int) ($current['revision'] ?? 0) !== $revision) throw ValidationException::withMessages(['revision' => 'Otra persona cambió el menú. Recarga antes de guardar.']);
            $existingHidden = collect($current['items'] ?? [])->mapWithKeys(fn ($item) => [$item['id'] => (bool) ($item['hidden'] ?? false)]);
            $items = array_map(function ($item) use ($actor, $existingHidden): array {
                $item['hidden'] = $actor->isSuperadmin()
                    ? (bool) ($item['hidden'] ?? $existingHidden->get($item['id'], false))
                    : $existingHidden->get($item['id'], false);
                return $item;
            }, $items);
            $row->update(['value' => json_encode(['revision' => $revision + 1, 'items' => $items, 'updated_by' => $actor->id], JSON_UNESCAPED_UNICODE)]);
        });
    }

    private function isEffectivelyHidden(array $nodes, string $id): bool
    {
        $seen = [];
        while (isset($nodes[$id]) && ! isset($seen[$id])) {
            if ($nodes[$id]['hidden']) return true;
            $seen[$id] = true;
            $parent = $nodes[$id]['parent'];
            if ($parent === null) break;
            $id = $parent;
        }
        return false;
    }

    public function menu(?User $actor): array
    {
        $base = config('adminlte.menu', []);
        if (! $actor || $actor->hasRole('Cliente')) return $base;
        $nodes = $this->effective();
        $build = function (?string $parent, array $trail = []) use (&$build, $nodes, $actor): array {
            $children = array_filter($nodes, fn ($node) => $node['parent'] === $parent);
            uasort($children, fn ($a, $b) => [$a['position'], $a['id']] <=> [$b['position'], $b['id']]);
            $result = [];
            foreach ($children as $id => $node) {
                if (isset($trail[$id]) || count($trail) > 5) continue;
                if ($node['hidden']) continue;
                if ($node['roles'] !== null && ! $actor->roles->contains(fn ($role) => in_array((int) $role->id, $node['roles'], true))) continue;
                foreach ($node['gates'] as $constraint) {
                    if (! Gate::forUser($actor)->any($constraint['abilities'], $constraint['model'])) continue 2;
                }
                $item = $node['original'];
                $item['text'] = $node['text'];
                if ($node['group']) {
                    $item['submenu'] = $build($id, $trail + [$id => true]);
                    if (! $item['submenu']) continue;
                }
                $result[] = $item;
            }
            return $result;
        };
        $fixed = array_values(array_filter($base, fn ($item) => isset($item['type']) || ! empty($item['topnav']) || ! empty($item['topnav_right'])));
        return [...$fixed, ...$build(null)];
    }
}
