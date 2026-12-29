<?php
namespace App\Services;
class QuickPaymentStripeGateway
{
    private const ELEMENTS_API_VERSION = '2026-09-30.endive';
    public function create(array $payload,string $key): array
    {
        $options = ['idempotency_key'=>$key];
        if (($payload['ui_mode'] ?? null) === 'elements') $options['stripe_version'] = self::ELEMENTS_API_VERSION;
        return (new \Stripe\StripeClient((string)config('services.stripe.secret')))->checkout->sessions->create($payload,$options)->toArray();
    }
    public function retrieve(string $id, bool $elements = false): array
    {
        $options = $elements ? ['stripe_version' => self::ELEMENTS_API_VERSION] : null;
        return (new \Stripe\StripeClient((string)config('services.stripe.secret')))->checkout->sessions->retrieve($id, null, $options)->toArray();
    }
    public function retrievePaymentIntent(string $id, bool $elements = false): array
    {
        $options = $elements ? ['stripe_version' => self::ELEMENTS_API_VERSION] : null;

        return (new \Stripe\StripeClient((string) config('services.stripe.secret')))
            ->paymentIntents
            ->retrieve($id, ['expand' => ['latest_charge']], $options)
            ->toArray();
    }
    public function expire(string $id, bool $elements = false): array
    {
        $options = $elements ? ['stripe_version' => self::ELEMENTS_API_VERSION] : null;
        return (new \Stripe\StripeClient((string)config('services.stripe.secret')))->checkout->sessions->expire($id, null, $options)->toArray();
    }
}
