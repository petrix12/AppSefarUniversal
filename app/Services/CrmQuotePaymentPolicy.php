<?php

namespace App\Services;

use App\Models\{CrmQuote, Servicio};
use App\Support\QuoteMoney;
use Illuminate\Support\Str;

class CrmQuotePaymentPolicy
{
    public function forQuote(CrmQuote $quote): array
    {
        return $this->terms($quote->total, $quote->servicio?->nombre ?: ($quote->profile?->content['service_name'] ?? $quote->title));
    }

    public function forSnapshot(array $snapshot): array
    {
        // New snapshots preserve the catalog name separately from editable sales copy.
        $serviceName = $snapshot['payment_service_name'] ?? null;
        if (! $serviceName && ! empty($snapshot['service_id'])) {
            $serviceName = Servicio::find($snapshot['service_id'])?->nombre;
        }

        return $this->terms($snapshot['total'], $serviceName ?: ($snapshot['service_name'] ?? ''));
    }

    public function terms(string|int|float $total, string $serviceName): array
    {
        $cents = QuoteMoney::cents($total);
        $name = Str::lower(Str::ascii($serviceName));
        $percent = match (true) {
            (bool) preg_match('/\bauditorias?\b/', $name) => 100,
            (bool) preg_match('/\bestrategia\b.*\b(administrativ[ao]|judicial|juridic[ao])\b/', $name),
            (bool) preg_match('/\brecurso de alzada\b/', $name) => 50,
            (bool) preg_match('/\bnacionalidad(?:es)?\b/', $name) => 20,
            // Preserve the previous amount rules for services outside these named families.
            default => $cents < 200000 ? 100 : ($cents < 600000 ? 50 : 20),
        };

        return ['initial_percent' => $percent, 'minimum_cents' => min($cents, max(100, intdiv($cents * $percent + 99, 100))),
            'installment_allowed' => $percent < 100];
    }
}
