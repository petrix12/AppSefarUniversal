<?php

namespace App\Http\Controllers;

use App\Models\CosStatusNotification;
use App\Services\CosStatusChangeTracker;
use Illuminate\Http\Request;

class CosStatusNotificationController extends Controller
{
    public function history(Request $request, CosStatusChangeTracker $tracker)
    {
        abort_if($request->user()->hasRole('Cliente'), 403);
        $data = $request->validate([
            'status' => ['nullable', 'in:pending,sending,sent,suppressed,superseded,uncertain,failed'],
            'user_id' => ['nullable', 'integer', 'min:1'],
        ]);
        $ready = $tracker->ready();
        $notifications = $ready ? CosStatusNotification::with(['user', 'mailLog'])
            ->whereHas('user', fn ($query) => app(\App\Services\ClientRestrictionService::class)->scopeVisible($query, $request->user()))
            ->when($data['status'] ?? null, fn ($q, $status) => $q->where('status', $status))
            ->when($data['user_id'] ?? null, fn ($q, $id) => $q->where('user_id', $id))
            ->latest('id')->paginate(30)->withQueryString() : null;
        return view('cos-notifications.history', compact('notifications', 'ready'));
    }
}
