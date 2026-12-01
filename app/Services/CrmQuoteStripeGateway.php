<?php
namespace App\Services;
/** The same primary Stripe account and payment elements used by the app. */
class CrmQuoteStripeGateway extends KalendiaStripeGateway
{
    public function cancel(string $id,string $key): array
    {
        return (new \Stripe\StripeClient((string)config('services.stripe.secret')))->paymentIntents
            ->cancel($id,['cancellation_reason'=>'requested_by_customer'],['idempotency_key'=>$key])->toArray();
    }
}
