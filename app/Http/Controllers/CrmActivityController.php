<?php

namespace App\Http\Controllers;

use App\Models\CrmActivity;
use App\Models\Lead;
use App\Models\User;
use App\Services\KalendiaTimezone;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class CrmActivityController extends Controller
{
    public function listing(Request $request)
    {
        $type = (string) $request->query('type', '');
        $query = CrmActivity::query()->with(['lead:id,nombre,email', 'client:id,name,email', 'createdBy:id,name']);
        $query->when(isset(CrmActivity::TYPES[$type]), fn ($q) => $q->where('type', $type));

        return view('crm.activities.index', [
            'activities' => $query->latest('occurred_at')->latest('id')->paginate(25)->withQueryString(),
            'type' => $type,
            'types' => CrmActivity::TYPES,
            'timezone' => KalendiaTimezone::preferred(),
        ]);
    }

    public function create(Request $request)
    {
        $lead = $request->filled('lead_id') ? Lead::find($request->integer('lead_id')) : null;
        $client = $request->filled('client_id') ? User::clients()->find($request->integer('client_id')) : null;
        abort_if($lead && $client, 422, 'Selecciona un único contacto.');
        return view('crm.activities.form', [
            'activity' => new CrmActivity(['type' => 'note', 'occurred_at' => now(), 'lead_id' => $lead?->id, 'client_id' => $client?->id]),
            'contactLabel' => $lead ? trim($lead->nombre . ' · ' . ($lead->email ?: '')) . ' (Lead)' : ($client ? trim($client->name . ' · ' . ($client->email ?: '')) . ' (Representado)' : ''),
            'action' => route('crm.activities.store'), 'method' => 'POST',
            'timezone' => KalendiaTimezone::preferred(),
        ]);
    }

    public function edit(CrmActivity $activity)
    {
        $activity->load(['lead:id,nombre,email', 'client:id,name,email']);
        return view('crm.activities.form', [
            'activity' => $activity,
            'contactLabel' => $activity->lead
                ? trim($activity->lead->nombre . ' · ' . ($activity->lead->email ?: '')) . ' (Lead)'
                : ($activity->client ? trim($activity->client->name . ' · ' . ($activity->client->email ?: '')) . ' (Representado)' : ''),
            'action' => route('crm.activities.update', $activity), 'method' => 'PUT',
            'timezone' => KalendiaTimezone::preferred(),
        ]);
    }

    public function store(Request $request)
    {
        $data = $this->validated($request);
        [$data['lead_id'], $data['client_id']] = $this->contactIds($request);
        $data['created_by_user_id'] = $request->user()->id;
        CrmActivity::create($data);

        return redirect()->to($this->activityUrl($data['lead_id']))->with('success', 'Actividad registrada.');
    }

    public function update(Request $request, CrmActivity $activity)
    {
        $data = $this->validated($request);
        [$data['lead_id'], $data['client_id']] = $this->contactIds($request);
        DB::transaction(function () use ($activity, $data): void {
            $current = CrmActivity::query()->lockForUpdate()->findOrFail($activity->id);
            $previousFollowUp = $current->follow_up_at?->format('Y-m-d H:i');
            $newFollowUp = filled($data['follow_up_at'] ?? null)
                ? Carbon::parse($data['follow_up_at'])->format('Y-m-d H:i')
                : null;

            $current->fill($data);
            if (array_key_exists('follow_up_at', $data) && $previousFollowUp !== $newFollowUp) {
                $current->follow_up_completed_at = null;
            }
            $current->save();
        });

        return redirect()->to($this->activityUrl($data['lead_id']))->with('success', 'Actividad actualizada.');
    }

    public function completeFollowUp(Request $request, CrmActivity $activity)
    {
        $data = $request->validate(['follow_up_at' => ['required', 'date']]);
        $expected = Carbon::parse($data['follow_up_at'])->timezone(config('app.timezone'));
        $now = now();
        CrmActivity::query()->whereKey($activity->id)
            ->where('follow_up_at', $expected)
            ->whereNull('follow_up_completed_at')
            ->update(['follow_up_completed_at' => $now, 'updated_at' => $now]);
        abort_unless($activity->fresh()?->follow_up_at?->equalTo($expected), 409,
            'La fecha de seguimiento cambió. Actualiza la ficha antes de completarlo.');

        return redirect()->to($this->activityUrl($activity->lead_id))->with('success', 'Seguimiento marcado como completado.');
    }

    private function activityUrl(?int $leadId): string
    {
        return $leadId ? route('crm.leads.show', $leadId) : route('crm.activities.index');
    }

    private function validated(Request $request): array
    {
        $data = $request->validate([
            'type' => ['required', Rule::in(array_keys(CrmActivity::TYPES))],
            'subject' => ['required', 'string', 'max:255'],
            'details' => ['nullable', 'string', 'max:10000'],
            'occurred_at' => ['required', 'date'],
            'follow_up_at' => ['nullable', 'date', 'after_or_equal:occurred_at'],
            'lead_id' => ['nullable', 'integer', 'exists:leads,id'],
            'client_id' => ['nullable', 'integer', 'exists:users,id'],
            'timezone' => ['nullable', 'timezone'],
        ]);

        $timezone = $data['timezone'] ?? config('app.timezone');
        foreach (['occurred_at', 'follow_up_at'] as $field) {
            if (filled($data[$field] ?? null)) {
                $data[$field] = Carbon::parse($data[$field], $timezone)->timezone(config('app.timezone'))->format('Y-m-d H:i:s');
            }
        }
        unset($data['timezone']);

        return $data;
    }

    private function contactIds(Request $request): array
    {
        $leadId = $request->integer('lead_id') ?: null;
        $clientId = $request->integer('client_id') ?: null;
        if ((bool) $leadId === (bool) $clientId) {
            throw ValidationException::withMessages(['contact_search' => 'Selecciona exactamente un lead o un representado de la lista.']);
        }
        if ($clientId) {
            if (! User::clients()->whereKey($clientId)->exists()) {
                throw ValidationException::withMessages(['contact_search' => 'El contacto seleccionado ya no está disponible.']);
            }
        }
        if ($leadId) {
            if (! Lead::whereKey($leadId)->exists()) {
                throw ValidationException::withMessages(['contact_search' => 'El lead seleccionado ya no existe.']);
            }
        }
        return [$leadId, $clientId];
    }
}
