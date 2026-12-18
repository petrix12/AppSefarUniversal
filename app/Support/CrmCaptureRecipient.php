<?php

namespace App\Support;

use App\Models\{CrmCaptureAsset, Lead, User};
use App\Services\CrmCaptureLinks;

/** An outbound recipient, never the staff member currently using the editor. */
final class CrmCaptureRecipient
{
    private array $urls = [];

    public function __construct(
        public readonly ?User $client,
        public readonly ?Lead $lead,
        public readonly array $defaults,
        public readonly int $expiresAt,
    ) {}

    public function url(CrmCaptureAsset $asset): string
    {
        return $this->urls[$asset->slug] ??= app(CrmCaptureLinks::class)->url($asset, $this);
    }

    public function identity(): string
    {
        return $this->client ? 'client:'.$this->client->id : ($this->lead ? 'lead:'.$this->lead->id : 'email:'.hash('sha256', $this->defaults['email']));
    }
}
