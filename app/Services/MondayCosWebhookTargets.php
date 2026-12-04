<?php

namespace App\Services;

use App\Models\MondayItem;
use App\Models\MondayItemValue;
use App\Models\User;
use Illuminate\Support\Facades\Schema;

/** Resolves only clients explicitly linked to affected Monday items. */
class MondayCosWebhookTargets
{
    public function userIds(array $event, ?string $itemId, ?string $boardId): array
    {
        if (! Schema::hasTable('users')) return [];
        $hasMondayId = Schema::hasColumn('users', 'monday_id');
        $ids = [];
        $itemIds = array_values(array_unique(array_filter(array_map('strval', [
            $itemId,
            data_get($event, 'item.id'), data_get($event, 'pulseId'), data_get($event, 'itemId'),
            $event['parentItemId'] ?? $event['parent_item_id'] ?? $event['parentPulseId'] ?? null,
            $event['newParentItemId'] ?? $event['new_parent_item_id'] ?? null,
        ]))));

        if ($itemIds === [] && $boardId && Schema::hasTable('monday_items') && Schema::hasColumn('monday_items', 'board_id')) {
            $itemIds = array_merge($itemIds, MondayItem::withTrashed()->where('board_id', $boardId)->pluck('id')->all());
        }
        if (Schema::hasTable('monday_items') && $itemIds && Schema::hasColumn('monday_items', 'parent_item_id')) {
            $itemIds = array_merge($itemIds, MondayItem::withTrashed()->whereIn('parent_item_id', $itemIds)->pluck('id')->all());
            $itemIds = array_merge($itemIds, MondayItem::withTrashed()->whereIn('id', $itemIds)
                ->whereNotNull('parent_item_id')->pluck('parent_item_id')->all());
        }
        if ($hasMondayId && $itemIds) {
            $ids = array_merge($ids, User::withoutGlobalScopes()->whereHas('roles', fn ($q) => $q->where('name', 'Cliente'))
                ->whereIn('monday_id', $itemIds)->whereNotNull('monday_id')->pluck('id')->all());
        }

        $passports = $this->passportsFromEvent($event);
        if (Schema::hasTable('monday_item_values') && Schema::hasColumn('monday_item_values', 'item_id')
            && Schema::hasColumn('monday_item_values', 'text') && Schema::hasColumn('monday_item_values', 'value') && $itemIds) {
            $values = MondayItemValue::query()->whereIn('item_id', $itemIds)->get(['text', 'value']);
            foreach ($values as $value) {
                foreach ($this->passportsFromLink($value->text) as $passport) $passports[] = $passport;
                foreach ($this->passportsFromLink(data_get($value->value, 'url')) as $passport) $passports[] = $passport;
                foreach ($this->passportsFromLink(data_get($value->value, 'text')) as $passport) $passports[] = $passport;
            }
        }
        $passports = array_values(array_unique($passports));
        if ($passports && Schema::hasColumn('users', 'passport')) {
            $clients = User::withoutGlobalScopes()->whereHas('roles', fn ($q) => $q->where('name', 'Cliente'))->whereIn('passport', $passports);
            if ($hasMondayId) $clients->where(fn ($q) => $q->whereNull('monday_id')->orWhere('monday_id', ''));
            $ids = array_merge($ids, $clients->pluck('id')->all());
        }

        return array_values(array_unique(array_map('intval', $ids)));
    }

    private function passportsFromEvent(array $event): array
    {
        $passports = [];
        $item = (array) ($event['item'] ?? []);
        foreach ((array) ($item['column_values'] ?? $event['column_values'] ?? []) as $value) {
            foreach ($this->passportsFromLink($value['text'] ?? null) as $passport) $passports[] = $passport;
            foreach ($this->passportsFromLink(data_get($value, 'value.url')) as $passport) $passports[] = $passport;
        }
        return $passports;
    }

    private function passportsFromLink(mixed $value): array
    {
        if (! is_string($value) || trim($value) === '') return [];
        $url = trim($value);
        if (! str_starts_with($url, 'http://') && ! str_starts_with($url, 'https://')) {
            $url = rtrim((string) config('app.url'), '/').'/'.ltrim($url, '/');
        }
        $parts = parse_url($url);
        $configuredHost = strtolower((string) parse_url((string) config('app.url'), PHP_URL_HOST));
        $host = strtolower((string) ($parts['host'] ?? ''));
        if (! in_array($host, array_filter([$configuredHost, 'app.sefaruniversal.com']), true)) return [];
        $segments = explode('/', trim((string) ($parts['path'] ?? ''), '/'));
        if (count($segments) !== 2 || $segments[0] !== 'tree') return [];
        $passport = rawurldecode($segments[1]);
        return trim($passport) !== '' && strlen($passport) <= 175 && preg_match('/^[^\x00-\x1F\x7F]+$/u', $passport) === 1
            && ! str_contains($passport, '/') && ! str_contains($passport, "\\") ? [$passport] : [];
    }
}
