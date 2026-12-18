<?php

namespace App\Http\Controllers;

use App\Models\Lead;
use App\Models\CrmActivity;
use App\Models\CrmQuote;
use App\Models\User;
use App\Services\KalendiaTimezone;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class CrmLeadController extends Controller
{
    public function listing(Request $request)
    {
        $filters = $request->validate([
            'q' => ['nullable', 'string', 'max:255'],
            'estado' => ['nullable', Rule::in([Lead::STATUS_OPEN, Lead::STATUS_CONVERTED, Lead::STATUS_LOST])],
            'etapa' => ['nullable', Rule::in(array_keys(Lead::STAGES))],
            'responsable' => ['nullable', 'regex:/^(mine|unassigned|[1-9][0-9]*)$/D'],
            'origen' => ['nullable', 'string', 'max:120'],
            'seguimiento' => ['nullable', Rule::in(['overdue', 'today', 'upcoming', 'none'])],
            'timezone' => ['nullable', 'timezone'],
        ]);
        $timezone = $filters['timezone'] ?? KalendiaTimezone::preferred();
        $query = Lead::query()->with(['assignee:id,name', 'convertedUser:id,name']);
        $query->withMin(['crmActivities as next_follow_up_at' => fn ($activities) => $activities->pendingFollowUp()], 'follow_up_at')
            ->withMax('crmActivities as last_activity_at', 'occurred_at')
            ->withCasts(['next_follow_up_at' => 'datetime', 'last_activity_at' => 'datetime']);
        $search = trim($filters['q'] ?? '');
        $estado = (string) $request->input('estado', Lead::STATUS_OPEN);
        $etapa = (string) $request->input('etapa', '');

        $query->when($search !== '', function ($leads) use ($search): void {
            $like = '%' . $search . '%';
            $leads->where(function ($match) use ($like): void {
                $match->where('nombre', 'like', $like)
                    ->orWhere('email', 'like', $like)
                    ->orWhere('telefono', 'like', $like)
                    ->orWhere('passport', 'like', $like);
            });
        });

        $query->when($estado !== '', fn ($leads) => $leads->where('estado', $estado));
        $query->when(isset(Lead::STAGES[$etapa]), fn ($leads) => $leads->where('etapa', $etapa));
        $assignee = $filters['responsable'] ?? '';
        if ($assignee === 'unassigned') {
            $query->whereNull('user_id');
        } elseif ($assignee !== '') {
            $query->where('user_id', $assignee === 'mine' ? $request->user()->id : (int) $assignee);
        }
        $query->when(filled($filters['origen'] ?? null), fn ($leads) => $leads->where('origen', trim($filters['origen'])));

        $followUp = $filters['seguimiento'] ?? '';
        if ($followUp === 'none') {
            $query->whereDoesntHave('crmActivities', fn ($activities) => $activities->pendingFollowUp());
        } elseif ($followUp !== '') {
            $query->whereHas('crmActivities', function ($activities) use ($followUp, $timezone): void {
                $activities->pendingFollowUp();
                if ($followUp === 'today') {
                    $start = now($timezone)->startOfDay();
                    $end = $start->copy()->addDay();
                    $activities->where('follow_up_at', '>=', $start->timezone(config('app.timezone')))
                        ->where('follow_up_at', '<', $end->timezone(config('app.timezone')));
                } elseif ($followUp === 'overdue') {
                    $activities->where('follow_up_at', '<', now());
                } else {
                    $activities->where('follow_up_at', '>=', now());
                }
            });
        }

        return view('crm.leads.index', [
            'leads' => $query->orderByRaw('next_follow_up_at IS NULL')->orderBy('next_follow_up_at')
                ->latest('leads.id')->paginate(25)->withQueryString(),
            'search' => $search,
            'estado' => $estado,
            'etapa' => $etapa,
            'stages' => Lead::STAGES,
            'filters' => $filters,
            'timezone' => $timezone,
            'internalUsers' => User::internalUsers()->orderBy('name')->get(['id', 'name']),
        ]);
    }

    public function show(Lead $lead)
    {
        $lead->load(['assignee:id,name', 'convertedUser:id,name']);

        return view('crm.leads.show', [
            'lead' => $lead,
            'nextFollowUp' => $lead->crmActivities()->pendingFollowUp()->orderBy('follow_up_at')->orderBy('id')->first(),
            'activities' => $lead->crmActivities()->with('createdBy:id,name')->latest('occurred_at')->latest('id')
                ->paginate(10, ['*'], 'activities_page')->withQueryString(),
            'quotes' => $lead->crmQuotes()->latest('id')->paginate(10, ['*'], 'quotes_page')->withQueryString(),
            'captureEvents' => \Schema::hasTable('crm_capture_events') ? \App\Models\CrmCaptureEvent::where('lead_id',$lead->id)->where('kind','crm.form_submitted')
                ->with('asset:id,name,title')->latest('id')->paginate(10,['*'],'forms_page')->withQueryString() : collect(),
            'activityTypes' => CrmActivity::TYPES,
            'quoteStatuses' => CrmQuote::STATUSES,
            'timezone' => KalendiaTimezone::preferred(),
        ]);
    }

    public function create()
    {
        return view('crm.leads.form', [
            'lead' => new Lead(['etapa' => Lead::STAGE_NEW, 'estado' => Lead::STATUS_OPEN]),
            'internalUsers' => User::internalUsers()->orderBy('name')->get(['id', 'name', 'email']),
            'action' => route('crm.leads.store'),
            'method' => 'POST',
        ]);
    }

    public function store(Request $request)
    {
        $lead = Lead::create($this->validatedData($request));

        return redirect()->route('crm.leads.edit', $lead)->with('success', 'Lead creado correctamente.');
    }

    public function edit(Lead $lead)
    {
        return view('crm.leads.form', [
            'lead' => $lead,
            'internalUsers' => User::internalUsers()->orderBy('name')->get(['id', 'name', 'email']),
            'action' => route('crm.leads.update', $lead),
            'method' => 'PUT',
        ]);
    }

    public function update(Request $request, Lead $lead)
    {
        $lead->update($this->validatedData($request, $lead));

        return redirect()->route('crm.leads.edit', $lead)->with('success', 'Lead actualizado correctamente.');
    }

    private function validatedData(Request $request, ?Lead $lead = null): array
    {
        $data = $request->validate([
            'nombre' => ['required', 'string', 'max:255'],
            'email' => ['nullable', 'email', 'max:255'],
            'telefono' => ['nullable', 'string', 'max:80'],
            'passport' => ['nullable', 'string', 'max:175'],
            'origen' => ['nullable', 'string', 'max:120'],
            'etapa' => ['required', 'string', 'max:80'],
            'estado' => ['required', Rule::in($lead?->estado === Lead::STATUS_CONVERTED
                ? [Lead::STATUS_OPEN, Lead::STATUS_CONVERTED, Lead::STATUS_LOST]
                : [Lead::STATUS_OPEN, Lead::STATUS_LOST])],
            'etapa' => ['required', Rule::in(array_keys(Lead::STAGES))],
            'user_id' => ['nullable', 'integer', 'exists:users,id'],
        ]);

        if (! empty($data['user_id'])) {
            abort_unless(User::internalUsers()->whereKey($data['user_id'])->exists(), 422, 'El responsable debe ser un usuario interno.');
        }

        if ($data['estado'] === Lead::STATUS_CONVERTED && ! $lead?->converted_at) {
            $data['converted_at'] = now();
        }

        return $data;
    }
}
