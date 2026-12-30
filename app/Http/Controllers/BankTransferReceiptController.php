<?php

namespace App\Http\Controllers;

use App\Models\QuickPayment;
use App\Services\BankTransferReceiptStorage;
use App\Services\ClientRestrictionService;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\StreamedResponse;

class BankTransferReceiptController extends Controller
{
    public function __invoke(Request $request, QuickPayment $payment, BankTransferReceiptStorage $storage): StreamedResponse
    {
        abort_unless(app(ClientRestrictionService::class)->canReview($request->user()), 403);
        abort_unless($payment->isBankTransfer() && $payment->status === 'declared', 404);
        $receipt = data_get($payment->payment_details, 'bank_transfer.receipt');
        abort_unless(is_array($receipt), 404);
        $bytes = $storage->read($receipt);

        return response()->streamDownload(function () use ($bytes): void {
            echo $bytes;
        }, $receipt['filename'] ?: 'recibo', [
            'Content-Type' => $receipt['mime_type'] ?: 'application/octet-stream',
            'Cache-Control' => 'private, no-store, max-age=0', 'Pragma' => 'no-cache',
            'X-Content-Type-Options' => 'nosniff', 'X-Frame-Options' => 'DENY',
            'Content-Security-Policy' => "sandbox; default-src 'none'",
        ]);
    }
}
