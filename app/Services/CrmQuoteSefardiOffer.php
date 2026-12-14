<?php

namespace App\Services;

use App\Support\QuoteMoney;

/**
 * Terms for the time-limited 2026 Carta de Naturaleza offer.
 * The layout is saved in each quote's profile and delivery snapshot.
 */
class CrmQuoteSefardiOffer
{
    public const LAYOUT = 'sefardi_2026';
    public const GENERAL_LAYOUT = 'sefardi_general';
    public const LAST_DAY = '2026-12-31';

    public static function usesDesign(array $content): bool
    {
        return in_array($content['layout'] ?? '', [self::LAYOUT, self::GENERAL_LAYOUT], true);
    }

    public static function applies(array $content): bool
    {
        return ($content['layout'] ?? '') === self::LAYOUT;
    }

    public static function minimumInitialPayment(array $content, int $subtotalCents, int $paidCents): ?int
    {
        if (!self::applies($content) || $paidCents > 0) return null;

        // The offer refers to professional fees, before separately stated taxes.
        return intdiv($subtotalCents * 30 + 99, 100);
    }

    public static function minimumForSnapshot(array $snapshot): int
    {
        $total = QuoteMoney::cents($snapshot['total']);
        $standard = $total < 200000 ? $total : ($total < 600000 ? intdiv($total + 1, 2) : intdiv($total + 4, 5));
        $offer = self::minimumInitialPayment($snapshot['content'] ?? [], QuoteMoney::cents($snapshot['subtotal']), 0);

        return min($total, max(100, $standard, $offer ?? 0));
    }
}
