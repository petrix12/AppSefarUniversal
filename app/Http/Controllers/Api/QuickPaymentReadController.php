<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\QuickPaymentReport;
use Illuminate\Http\Request;

class QuickPaymentReadController extends Controller
{
    public function __invoke(Request $request, QuickPaymentReport $report)
    {
        abort_unless($request->user() && ! $request->user()->hasRole('Cliente') && $request->user()->can('admin.payments'), 403);
        $data = $request->validate([
            'updated_since' => ['nullable', 'date'], 'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
            'page' => ['nullable', 'integer', 'min:1'],
        ]);
        $query = $report->query($request->user())->orderBy('id');
        if (isset($data['updated_since'])) {
            $since = \Carbon\Carbon::parse($data['updated_since'])->setTimezone(config('app.timezone'))->toDateTimeString();
            $query->where(function ($query) use ($since): void {
                $query->where('quick_payments.updated_at', '>=', $since)
                    ->orWhereHas('invoice.compras', fn ($receipt) => $receipt->where('source', 'quick_payment')
                        ->where('updated_at', '>=', $since));
                if (\Illuminate\Support\Facades\Schema::hasTable('quick_payment_allocations')) {
                    $query->orWhereHas('allocations', fn ($allocation) => $allocation->where('updated_at', '>=', $since))
                        ->orWhereHas('allocations.invoice.compras', fn ($receipt) => $receipt->where('source', 'quick_payment')->where('updated_at', '>=', $since));
                }
            });
        }
        $payments = $query->paginate($data['per_page'] ?? 50);
        return response()->json([
            'data' => $payments->getCollection()->map(fn ($payment) => $report->row($payment)),
            'meta' => ['page' => $payments->currentPage(), 'last_page' => $payments->lastPage(), 'total' => $payments->total()],
        ])->header('Cache-Control', 'private, no-store');
    }
}
