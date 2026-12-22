<?php

namespace App\Http\Controllers\Billing;

use App\Models\User;
use App\Notifications\Account\InvoicePaymentFailed;
use App\Notifications\Account\SubscriptionEnded;
use App\Services\PlanService;
use Illuminate\Support\Facades\Log;
use Laravel\Cashier\Cashier;
use Laravel\Cashier\Http\Controllers\WebhookController;

class StripeWebhookController extends WebhookController
{
    /**
     * Age in seconds after which an event is treated as a retried delivery whose payload may be out of date.
     */
    private const STALE_EVENT_SECONDS = 300;

    public function __construct(protected PlanService $planService)
    {
        // Fail closed if the webhook secret is missing — Cashier's parent only
        // attaches signature verification when this is set, so an unset value
        // silently turns the endpoint into "anyone can forge billing events."
        if (! config('cashier.webhook.secret')) {
            abort(500, 'Stripe webhook secret is not configured.');
        }

        parent::__construct();
    }

    /**
     * New subscription. Checkout can create it as already active, in which case
     * Stripe may never send a subscription.updated, so the plan is granted here too.
     *
     * Other statuses are ignored: events can arrive out of order, and a late
     * "incomplete" must not overwrite the state set by subscription.updated.
     *
     * Stripe retries failed deliveries for days, so an old event is checked against
     * the subscription's current state first. Otherwise a retry that arrives after
     * a cancellation would grant the plan again, with nothing left to expire it.
     */
    public function handleCustomerSubscriptionCreated(array $payload): void
    {
        if ($this->isStale($payload)) {
            $current = $this->retrieveSubscription($payload['data']['object']['id']);

            if (! in_array($current['status'] ?? null, ['active', 'trialing'])) {
                return;
            }

            $payload['data']['object'] = $current;
        }

        parent::handleCustomerSubscriptionCreated($payload);

        $stripeSubscription = $payload['data']['object'];

        if (in_array($stripeSubscription['status'], ['active', 'trialing'])) {
            $this->syncSubscription($stripeSubscription);
        }
    }

    /**
     * Subscription status or plan changed: incomplete → active, plan changes via
     * the customer portal, and dunning transitions (active → past_due → unpaid).
     */
    public function handleCustomerSubscriptionUpdated(array $payload): void
    {
        parent::handleCustomerSubscriptionUpdated($payload);

        $this->syncSubscription($payload['data']['object']);
    }

    /**
     * Whether the event was created long enough ago that it must be a retried delivery.
     */
    private function isStale(array $payload): bool
    {
        return isset($payload['created']) && now()->getTimestamp() - (int) $payload['created'] > self::STALE_EVENT_SECONDS;
    }

    /**
     * The subscription as Stripe has it right now.
     *
     * @return array<string, mixed>
     */
    protected function retrieveSubscription(string $id): array
    {
        return Cashier::stripe()->subscriptions->retrieve($id)->toArray();
    }

    /**
     * Mirror the subscription onto the user and grant the matching plan if it is paid for.
     */
    private function syncSubscription(array $stripeSubscription): void
    {
        $user = User::where('stripe_id', $stripeSubscription['customer'])->first();

        if (! $user) {
            return;
        }

        $priceId = $stripeSubscription['items']['data'][0]['price']['id'] ?? null;
        $status = $stripeSubscription['status'];

        // Mirror Stripe's state onto the user so the rest of the app (promo guard,
        // dunning banner) doesn't have to round-trip through Cashier or Stripe.
        $user->update([
            'stripe_subscription_id' => $stripeSubscription['id'],
            'stripe_status' => $status,
        ]);

        if (in_array($status, ['active', 'trialing'])) {
            $planName = $this->getPlanNameFromPriceId($priceId);
            if ($planName === 'free') {
                Log::warning('Stripe subscription has a price that matches no plan; plan not granted.', [
                    'price_id' => $priceId,
                    'subscription_id' => $stripeSubscription['id'],
                ]);

                return;
            }

            $this->planService->grantPlan(
                user: $user,
                plan: $planName,
                duration: null, // indefinite — Cashier manages renewal
                source: "stripe_subscription:{$priceId}",
                isTrial: false,
            );
        }
    }

    /**
     * Subscription cancelled (whether by user or by Stripe after retries failed).
     * Run the downgrade and send the "ended" email.
     */
    public function handleCustomerSubscriptionDeleted(array $payload): void
    {
        parent::handleCustomerSubscriptionDeleted($payload);

        $stripeSubscription = $payload['data']['object'];
        $user = User::where('stripe_id', $stripeSubscription['customer'])->first();

        if (! $user) {
            return;
        }

        $result = $this->planService->expirePlan($user, 'stripe_subscription_cancelled');

        $user->update([
            'stripe_subscription_id' => null,
            'stripe_status' => null,
        ]);

        // Only notify if there was actually a non-free plan to end (avoids
        // spamming users whose subscription was already in the free state).
        if ($result['previous_plan_key'] !== 'free') {
            $user->fresh()->notify(new SubscriptionEnded(
                $result['previous_plan_name'],
                $result['deactivated'],
            ));
        }
    }

    /**
     * Invoice payment failed — Stripe will retry per the dunning settings.
     * Notify the user so they can update their card before retries are exhausted.
     */
    public function handleInvoicePaymentFailed(array $payload): void
    {
        // Cashier's base WebhookController has no default handler for this event,
        // so we don't call parent. We just notify the user — Cashier mirrors the
        // status (past_due, then canceled) via separate customer.subscription.updated
        // and customer.subscription.deleted events.
        $invoice = $payload['data']['object'];
        $user = User::where('stripe_id', $invoice['customer'])->first();

        if (! $user) {
            return;
        }

        $user->notify(new InvoicePaymentFailed(
            amountCents: $invoice['amount_due'] ?? null,
            currency: $invoice['currency'] ?? null,
        ));
    }

    private function getPlanNameFromPriceId(?string $priceId): string
    {
        if (! $priceId) {
            return 'free';
        }

        foreach (config('mailflusher.plans') as $key => $plan) {
            if (isset($plan['stripe_price_id']) && $plan['stripe_price_id'] === $priceId) {
                return $key;
            }
        }

        return 'free';
    }
}
