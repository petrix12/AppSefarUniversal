<?php
namespace App\Services;
class QuickPaymentStripeGateway
{
    public function create(array $payload,string $key): array
    {
        return (new \Stripe\StripeClient((string)config('services.stripe.secret')))->checkout->sessions->create($payload,['idempotency_key'=>$key])->toArray();
    }
    public function retrieve(string $id): array
    {
        return (new \Stripe\StripeClient((string)config('services.stripe.secret')))->checkout->sessions->retrieve($id)->toArray();
    }
}
