<?php

namespace App\Http\Controllers;

use App\Models\AutomationWebhookSource;
use App\Models\User;
use App\Services\AutomationWebhookService;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Crypt;

class AutomationWebhookAdminController extends Controller
{
    public function index()
    {
        $this->ensureSchema();
        return view('automations.webhooks.index', [
            'sources' => AutomationWebhookSource::query()->withCount('deliveries')->latest()->paginate(20),
            'recentDeliveries' => \App\Models\AutomationWebhookDelivery::query()->with('source:id,name')->latest()->limit(25)
                ->get(['id', 'source_id', 'event_name', 'status', 'created_at', 'processed_at', 'failure_code']),
        ]);
    }

    public function create(Request $request)
    {
        $this->ensureSchema();
        return view('automations.webhooks.form', ['source' => new AutomationWebhookSource(), 'clients' => $this->clientOptions($request)]);
    }

    public function store(Request $request)
    {
        $this->ensureSchema();
        $data = $this->validated($request);
        $secret = Str::random(64);
        $source = AutomationWebhookSource::create([
            ...$data,
            'source_key' => Str::random(40),
            'secret' => $secret,
            'is_enabled' => false,
        ]);

        return redirect()->route('admin.automation-webhooks.edit', $source)->with('one_time_secret', Crypt::encryptString($secret))
            ->with('success', 'Fuente creada desactivada. Copia el secreto ahora; no volverá a mostrarse.');
    }

    public function edit(Request $request, string $source)
    {
        $this->ensureSchema();
        $source = $this->findSource($source);
        return view('automations.webhooks.form', ['source' => $source, 'clients' => $this->clientOptions($request, $source)]);
    }

    public function update(Request $request, string $source)
    {
        $this->ensureSchema();
        $source = $this->findSource($source);
        $data = $this->validated($request);
        $enabled = $request->boolean('is_enabled');
        $source->update([
            ...$data,
            'is_enabled' => $enabled,
            'enabled_at' => $enabled ? ($source->enabled_at ?: now()) : null,
        ]);
        return back()->with('success', 'Configuración guardada.');
    }

    public function disable(string $source)
    {
        $this->ensureSchema();
        $source = $this->findSource($source);
        $source->update(['is_enabled' => false, 'enabled_at' => null]);
        return back()->with('success', 'Fuente desactivada; se conserva el historial.');
    }

    public function dryRun(Request $request, string $source, AutomationWebhookService $service)
    {
        $this->ensureSchema();
        $source = $this->findSource($source);
        abort_if(strlen($request->getContent()) > AutomationWebhookService::MAX_BODY_BYTES, 413);
        $request->validate(['event' => ['required', 'string', 'max:20'], 'data' => ['nullable', 'array']]);
        $matches = $service->dryRun($source, $request->string('event')->toString(), $request->input('data', []));
        if ($request->expectsJson()) {
            return response()->json(['matches' => $matches]);
        }
        return redirect()->route('admin.automation-webhooks.edit', $source)->with('webhook_preview', $matches);
    }

    private function validated(Request $request): array
    {
        if ($request->exists('allowed_events_text')) {
            $request->merge(['allowed_events' => array_values(array_filter(array_map('trim', preg_split('/\\R/', (string) $request->input('allowed_events_text')) ?: [])))]);
        }
        if ($request->exists('allowed_data_fields_text')) {
            $request->merge(['allowed_data_fields' => array_values(array_filter(array_map('trim', preg_split('/\\R/', (string) $request->input('allowed_data_fields_text')) ?: [])))]);
        }
        $data = $request->validate([
            'name' => ['required', 'string', 'max:100'],
            'is_enabled' => ['sometimes', 'boolean'],
            'client_id' => ['required', 'integer', 'exists:users,id'],
            'allowed_events' => ['required', 'array', 'min:1', 'max:20'],
            'allowed_events.*' => ['required', 'string', 'regex:/^[a-zA-Z0-9._-]{1,20}$/', 'distinct'],
            'allowed_data_fields' => ['nullable', 'array', 'max:20'],
            'allowed_data_fields.*' => ['required', 'string', 'regex:/^[a-zA-Z][a-zA-Z0-9_-]{0,49}$/', 'distinct'],
        ]);
        abort_unless(User::query()->clients()->whereKey($data['client_id'])->exists(), 422);
        return [
            'name' => $data['name'],
            'client_id' => $data['client_id'],
            'allowed_events' => $data['allowed_events'],
            'allowed_data_fields' => $data['allowed_data_fields'] ?? [],
        ];
    }

    private function clientOptions(Request $request, ?AutomationWebhookSource $source = null)
    {
        $search = trim((string) $request->query('client_search', ''));
        return User::query()->clients()
            ->when($search !== '', fn ($query) => ctype_digit($search)
                ? $query->whereKey((int) $search)
                : $query->where('name', 'like', '%'.str_replace(['%', '_'], ['\\%', '\\_'], $search).'%'))
            ->when($search === '' && $source?->client_id, fn ($query) => $query->whereKey($source->client_id))
            ->orderBy('name')->limit(50)->get(['id', 'name']);
    }

    private function ensureSchema(): void
    {
        abort_unless(Schema::hasTable('automation_webhook_sources') && Schema::hasTable('automation_webhook_deliveries'), 503, 'Webhook module is not installed.');
    }

    private function findSource(string $id): AutomationWebhookSource
    {
        abort_unless(ctype_digit($id), 404);
        return AutomationWebhookSource::query()->findOrFail((int) $id);
    }
}
