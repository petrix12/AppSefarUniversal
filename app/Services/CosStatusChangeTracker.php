<?php

namespace App\Services;

use App\Jobs\SendCosStatusNotification;
use App\Models\{CosStatusNotification, CosStatusState, User};
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class CosStatusChangeTracker
{
    public function __construct(private CosStatusCatalog $catalog) {}

    public function ready(): bool
    {
        return Schema::hasTable('cos_status_states') && Schema::hasTable('cos_status_notifications');
    }

    /** Capture the old COS before a provider changes any of its local inputs. */
    public function prepare(User $user): void
    {
        if (! $this->ready() || ! $user->hasRole('Cliente')) return;
        DB::transaction(function () use ($user): void {
            $locked = User::whereKey($user->id)->lockForUpdate()->firstOrFail();
            if (CosStatusState::where('user_id', $user->id)->exists()) return;
            $statuses = $this->catalog->resolve(is_array($locked->arraycos) ? $locked->arraycos : []);
            foreach ($statuses as &$status) $status['revision'] = 0;
            unset($status);
            CosStatusState::create([
                'user_id' => $user->id, 'statuses' => $statuses, 'revision' => 0,
                'fingerprint' => $this->catalog->snapshotFingerprint($statuses),
                'source' => 'baseline', 'calculated_at' => now(),
            ]);
        });
    }

    /** Called in the same transaction that saves users.arraycos, under its user lock. */
    public function record(User $user, array $previousCalculated, array $calculated, bool $notify, string $source): void
    {
        if (! $this->ready() || ! $user->hasRole('Cliente')) return;
        $state = CosStatusState::where('user_id', $user->id)->lockForUpdate()->first();
        // Page refreshes and migration runs must not consume a queued webhook transition.
        // users.arraycos still receives the newest calculation in the caller's transaction.
        if (! $notify && $state) return;
        $current = $this->catalog->resolve($calculated);
        $previous = $state ? $state->statuses : $this->catalog->resolve($previousCalculated);
        $fingerprint = $this->catalog->snapshotFingerprint($current);
        if ($state && hash_equals($state->fingerprint, $fingerprint)) {
            // Text/amount/order changes never create a transition or an email.
            return;
        }
        $revision = ($state?->revision ?? 0) + 1;
        foreach ($current as $cosId => &$status) {
            $before = $previous[$cosId] ?? null;
            $status['revision'] = $before && hash_equals($this->catalog->fingerprint($before), $this->catalog->fingerprint($status))
                ? ($before['revision'] ?? $state?->revision ?? $revision) : $revision;
        }
        unset($status);
        CosStatusState::updateOrCreate(['user_id' => $user->id], [
            'statuses' => $current, 'fingerprint' => $fingerprint, 'revision' => $revision,
            'source' => $source, 'calculated_at' => now(),
        ]);

        // No mass welcome emails on initial migration, missing snapshots or manual recalculations.
        if (! $notify || ! config('cos_notifications.enabled', true) || $previous === []) return;
        foreach ($current as $cosId => $status) {
            $before = $previous[$cosId] ?? null;
            $statusFingerprint = $this->catalog->fingerprint($status);
            if ($before && hash_equals($this->catalog->fingerprint($before), $statusFingerprint)) continue;
            $notification = CosStatusNotification::create([
                'user_id' => $user->id, 'cos_id' => $cosId, 'revision' => $revision,
                'previous_status' => $before, 'current_status' => $status,
                'status_fingerprint' => $statusFingerprint, 'source' => $source, 'status' => 'pending',
            ]);
            DB::afterCommit(fn () => SendCosStatusNotification::dispatch($notification->id));
        }
    }
}
