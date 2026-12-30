<?php

namespace App\Services;

use App\Jobs\SendBankTransferNotification;
use App\Mail\BankTransferDeclared;
use App\Models\QuickPayment;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Throwable;

class QuickPaymentBankTransfer
{
    public const CURRENCIES = ['EUR' => 'EUR · Euro'];

    public function __construct(private BankTransferReceiptStorage $receipts) {}

    public function configured(): bool
    {
        return Schema::hasTable('quick_payments')
            && Schema::hasColumns('quick_payments', ['payment_method', 'payment_details']);
    }

    public function declare(array $data, UploadedFile $receipt): QuickPayment
    {
        abort_unless($this->configured(), 503, 'La declaración de transferencias no está disponible en este momento.');
        $currency = $data['currency'];
        $minor = StripeMoney::minor($data['amount'], $currency);
        if ($minor < 100 || $minor > 10000000) {
            throw ValidationException::withMessages(['amount' => 'El importe declarado debe estar entre 1 y 100.000 EUR.']);
        }
        $details = $data['payment_details'];
        $details['bank_transfer'] = [
            'paid_on' => $data['transfer_paid_on'], 'bank' => trim($data['transfer_bank']),
            'reference' => trim($data['transfer_reference']), 'notes' => trim($data['transfer_notes'] ?? ''),
            'receipt' => ['mime_type' => $receipt->getMimeType(), 'size' => $receipt->getSize(),
                'sha256' => hash_file('sha256', $receipt->getRealPath())],
        ];
        $storedPath = null;
        try {
            $payment = DB::transaction(function () use ($data, $details, $minor, $currency, $receipt, &$storedPath): QuickPayment {
                $payment = QuickPayment::firstOrCreate(['token_hash' => hash('sha256', $data['request_key'])], [
                    'uuid' => (string) Str::uuid(), 'payer_name' => trim($data['payer_name']),
                    'payer_email' => mb_strtolower(trim($data['payer_email'])), 'payment_concept' => $data['payment_concept'],
                    'amount_minor' => $minor, 'currency' => $currency, 'status' => 'declared',
                    'payment_method' => 'bank_transfer', 'stripe_mode' => 'none', 'payment_details' => $details,
                    'reconciliation_status' => 'needs_review',
                ]);
                $created = $payment->wasRecentlyCreated;
                $row = QuickPayment::whereKey($payment->id)->lockForUpdate()->firstOrFail();
                $storedDetails = $row->payment_details ?? [];
                unset($storedDetails['bank_transfer']['receipt']['path'], $storedDetails['bank_transfer']['receipt']['filename']);
                abort_unless($row->isBankTransfer() && $row->status === 'declared'
                    && $row->payer_name === trim($data['payer_name'])
                    && $row->payer_email === mb_strtolower(trim($data['payer_email']))
                    && $row->payment_concept === $data['payment_concept'] && $row->amount_minor === $minor
                    && $row->currency === $currency && $storedDetails === $details,
                    409, 'La referencia ya corresponde a otra solicitud. Abre un formulario nuevo.');
                if ($created) {
                    $uploaded = $this->receipts->store($receipt, $row->uuid);
                    $storedPath = $uploaded['path'];
                    $storedDetails['bank_transfer']['receipt'] = $uploaded;
                    $row->update(['payment_details' => $storedDetails]);
                }

                return $row;
            });
        } catch (Throwable $exception) {
            if ($storedPath) {
                $this->receipts->delete($storedPath);
            }
            throw $exception;
        }
        if (! $payment->notification_sent_at) {
            try {
                SendBankTransferNotification::dispatchAfterResponse($payment->id);
            } catch (Throwable $exception) {
                \Log::warning('Aviso de transferencia pendiente.', ['payment_id' => $payment->id, 'error_type' => $exception::class]);
            }
        }

        return $payment;
    }

    public function notify(int $id): void
    {
        $payment = DB::transaction(function () use ($id): ?QuickPayment {
            $row = QuickPayment::whereKey($id)->lockForUpdate()->firstOrFail();
            if (! $row->isBankTransfer() || $row->status !== 'declared'
                || $row->notification_sent_at || $row->notification_leased_until?->isFuture()) {
                return null;
            }
            $row->update(['notification_leased_until' => now()->addMinutes(5)]);

            return $row;
        });
        if (! $payment) {
            return;
        }
        try {
            $addresses = array_values(array_unique(array_merge(TeamleaderPhasePaymentRecipients::ADDRESSES, ['contabilidad@sefarvzla.com'])));
            Mail::to($addresses)->send(new BankTransferDeclared($payment));
            $payment->update(['notification_sent_at' => now(), 'notification_leased_until' => null, 'notification_failed' => false]);
        } catch (Throwable) {
            $payment->update(['notification_leased_until' => null, 'notification_failed' => true]);
        }
    }
}
