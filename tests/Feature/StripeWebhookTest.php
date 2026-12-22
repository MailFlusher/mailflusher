<?php

namespace Tests\Feature;

use App\Http\Controllers\Billing\StripeWebhookController;
use App\Models\Alias;
use App\Notifications\Account\InvoicePaymentFailed;
use App\Notifications\Account\SubscriptionEnded;
use App\Services\PlanService;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class StripeWebhookTest extends TestCase
{
    use LazilyRefreshDatabase;

    protected StripeWebhookController $controller;

    protected function setUp(): void
    {
        parent::setUp();
        parent::setUpSanctum();

        // The controller fail-closes if the webhook secret is missing; set a
        // fake one for the test so the constructor passes.
        config(['cashier.webhook.secret' => 'whsec_test_fake']);

        $this->controller = app(StripeWebhookController::class);

        // Wire a Stripe customer id onto the test user so the webhook can find them.
        $this->user->update(['stripe_id' => 'cus_test123']);

        // Set known stripe price IDs for predictable lookup in tests.
        config([
            'mailflusher.plans.standard.stripe_price_id' => 'price_standard_test',
            'mailflusher.plans.pro.stripe_price_id' => 'price_pro_test',
        ]);
    }

    /**
     * Returns a minimum-viable subscription payload that satisfies Cashier's base
     * handleCustomerSubscriptionUpdated. Use `array_merge_recursive` or splat to
     * customize.
     */
    protected function subscriptionPayload(array $overrides = []): array
    {
        return [
            'data' => ['object' => array_merge([
                'id' => 'sub_test',
                'customer' => 'cus_test123',
                'status' => 'active',
                'items' => ['data' => [[
                    'id' => 'si_test',
                    'price' => ['id' => 'price_pro_test', 'product' => 'prod_test'],
                    'quantity' => 1,
                ]]],
                'cancel_at_period_end' => false,
                'current_period_end' => time() + 30 * 86400,
                'metadata' => [],
            ], $overrides)],
        ];
    }

    #[Test]
    public function subscription_updated_active_grants_plan_via_plan_service()
    {
        $this->controller->handleCustomerSubscriptionUpdated($this->subscriptionPayload());

        $this->user->refresh();

        $this->assertSame('pro', $this->user->plan);
        $this->assertNull($this->user->plan_expires_at, 'paid grants are indefinite');

        $this->assertDatabaseHas('plan_grants', [
            'user_id' => $this->user->id,
            'plan' => 'pro',
            'source' => 'stripe_subscription:price_pro_test',
            'ends_at' => null,
        ]);
    }

    #[Test]
    public function subscription_updated_clears_trial_state_on_conversion()
    {
        $this->user->update([
            'plan' => 'pro',
            'plan_expires_at' => now()->addDays(5),
            'trial_ends_at' => now()->addDays(5),
            'trial_reminder_stage' => 7,
            'has_used_trial' => true,
        ]);

        $this->controller->handleCustomerSubscriptionUpdated($this->subscriptionPayload());

        $this->user->refresh();

        $this->assertNull($this->user->trial_ends_at);
        $this->assertNull($this->user->trial_reminder_stage);
        $this->assertNull($this->user->plan_expires_at);
        $this->assertTrue($this->user->has_used_trial, 'has_used_trial persists across conversion');
    }

    #[Test]
    public function subscription_deleted_runs_downgrade_and_sends_notification()
    {
        Notification::fake();

        Alias::factory()->count(15)->create([
            'user_id' => $this->user->id,
            'active' => true,
        ]);

        $this->user->update(['plan' => 'pro']);

        $this->controller->handleCustomerSubscriptionDeleted(
            $this->subscriptionPayload(['status' => 'canceled'])
        );

        $this->user->refresh();

        $this->assertSame('free', $this->user->plan);
        $this->assertSame(10, $this->user->aliases()->where('active', true)->count(), '5 excess aliases deactivated');

        Notification::assertSentTo(
            $this->user,
            SubscriptionEnded::class,
            fn ($n) => $n->previousPlanName === 'Pro' && $n->deactivated['aliases'] === 5,
        );
    }

    #[Test]
    public function invoice_payment_failed_notifies_user()
    {
        Notification::fake();

        $this->controller->handleInvoicePaymentFailed([
            'data' => ['object' => [
                'customer' => 'cus_test123',
                'amount_due' => 500,
                'currency' => 'eur',
            ]],
        ]);

        Notification::assertSentTo(
            $this->user,
            InvoicePaymentFailed::class,
            fn ($n) => $n->amountCents === 500 && $n->currency === 'eur',
        );
    }

    #[Test]
    public function webhook_for_unknown_customer_is_noop()
    {
        Notification::fake();

        $this->controller->handleInvoicePaymentFailed([
            'data' => ['object' => [
                'customer' => 'cus_nonexistent',
                'amount_due' => 500,
                'currency' => 'eur',
            ]],
        ]);

        Notification::assertNothingSent();
    }

    #[Test]
    public function subscription_updated_mirrors_stripe_status_and_subscription_id_onto_user()
    {
        $this->controller->handleCustomerSubscriptionUpdated($this->subscriptionPayload());

        $this->user->refresh();

        $this->assertSame('sub_test', $this->user->stripe_subscription_id);
        $this->assertSame('active', $this->user->stripe_status);
    }

    #[Test]
    public function subscription_updated_past_due_does_not_grant_plan_but_records_status()
    {
        $this->user->update(['plan' => 'pro']);

        $this->controller->handleCustomerSubscriptionUpdated(
            $this->subscriptionPayload(['status' => 'past_due'])
        );

        $this->user->refresh();

        $this->assertSame('past_due', $this->user->stripe_status);
        $this->assertSame('sub_test', $this->user->stripe_subscription_id);
        // Plan remains pro — they still have access while Stripe retries.
        $this->assertSame('pro', $this->user->plan);
        $this->assertTrue($this->user->hasPastDuePayment());
    }

    #[Test]
    public function subscription_deleted_clears_stripe_status_and_subscription_id()
    {
        $this->user->update([
            'plan' => 'pro',
            'stripe_subscription_id' => 'sub_test',
            'stripe_status' => 'past_due',
        ]);

        $this->controller->handleCustomerSubscriptionDeleted(
            $this->subscriptionPayload(['status' => 'canceled'])
        );

        $this->user->refresh();

        $this->assertNull($this->user->stripe_subscription_id);
        $this->assertNull($this->user->stripe_status);
        $this->assertFalse($this->user->hasPastDuePayment());
    }

    #[Test]
    public function subscription_updated_persists_cashier_subscription_row()
    {
        // Regression guard for the UUID/bigint mismatch fix: prod schema previously
        // had subscriptions.user_id as bigint, which silently failed for UUID users.
        $this->controller->handleCustomerSubscriptionUpdated($this->subscriptionPayload());

        $this->assertDatabaseHas('subscriptions', [
            'user_id' => $this->user->id,
            'stripe_id' => 'sub_test',
            'stripe_status' => 'active',
            'stripe_price' => 'price_pro_test',
        ]);

        // Cashier's helpers should now work end-to-end.
        $this->assertTrue($this->user->fresh()->subscribed('default'));
    }

    #[Test]
    public function has_past_due_payment_returns_false_for_other_statuses()
    {
        $this->user->update(['stripe_status' => null]);
        $this->assertFalse($this->user->hasPastDuePayment());

        $this->user->update(['stripe_status' => 'active']);
        $this->assertFalse($this->user->fresh()->hasPastDuePayment());

        $this->user->update(['stripe_status' => 'past_due']);
        $this->assertTrue($this->user->fresh()->hasPastDuePayment());
    }

    #[Test]
    public function subscription_created_active_grants_plan_via_plan_service()
    {
        $this->controller->handleCustomerSubscriptionCreated($this->subscriptionPayload());

        $this->user->refresh();

        $this->assertSame('pro', $this->user->plan);
        $this->assertNull($this->user->plan_expires_at);
        $this->assertSame('sub_test', $this->user->stripe_subscription_id);
        $this->assertSame('active', $this->user->stripe_status);

        $this->assertDatabaseHas('plan_grants', [
            'user_id' => $this->user->id,
            'plan' => 'pro',
            'source' => 'stripe_subscription:price_pro_test',
            'ends_at' => null,
        ]);
        $this->assertDatabaseHas('subscriptions', [
            'user_id' => $this->user->id,
            'stripe_id' => 'sub_test',
            'stripe_status' => 'active',
        ]);
    }

    #[Test]
    public function subscription_created_during_trial_clears_plan_expiry()
    {
        $this->user->update([
            'plan' => 'pro',
            'plan_expires_at' => now()->addDays(5),
            'trial_ends_at' => now()->addDays(5),
            'has_used_trial' => true,
        ]);

        $this->controller->handleCustomerSubscriptionCreated($this->subscriptionPayload());

        $this->user->refresh();

        $this->assertSame('pro', $this->user->plan);
        $this->assertNull($this->user->plan_expires_at);
        $this->assertNull($this->user->trial_ends_at);
    }

    #[Test]
    public function subscription_created_incomplete_does_not_grant_plan()
    {
        $this->user->update(['plan' => 'free']);

        $this->controller->handleCustomerSubscriptionCreated(
            $this->subscriptionPayload(['status' => 'incomplete'])
        );

        $this->user->refresh();

        $this->assertSame('free', $this->user->plan);
        $this->assertNull($this->user->stripe_subscription_id);
        $this->assertDatabaseMissing('plan_grants', ['user_id' => $this->user->id]);
    }

    #[Test]
    public function late_incomplete_subscription_created_does_not_overwrite_active_state()
    {
        // Stripe does not guarantee event order.
        $this->controller->handleCustomerSubscriptionUpdated($this->subscriptionPayload());
        $this->controller->handleCustomerSubscriptionCreated(
            $this->subscriptionPayload(['status' => 'incomplete'])
        );

        $this->user->refresh();

        $this->assertSame('pro', $this->user->plan);
        $this->assertSame('active', $this->user->stripe_status);
    }

    /**
     * A controller whose view of Stripe's current subscription state is fixed, so no API call is made.
     */
    protected function controllerSeeingStripeStatus(string $status): StripeWebhookController
    {
        $current = $this->subscriptionPayload(['status' => $status])['data']['object'];

        return new class(app(PlanService::class), $current) extends StripeWebhookController
        {
            public function __construct(PlanService $planService, private array $current)
            {
                parent::__construct($planService);
            }

            protected function retrieveSubscription(string $id): array
            {
                return $this->current;
            }
        };
    }

    #[Test]
    public function retried_subscription_created_does_not_regrant_plan_after_cancellation()
    {
        $this->user->update(['plan' => 'free']);

        $payload = $this->subscriptionPayload();
        $payload['created'] = now()->subHours(6)->getTimestamp();

        $this->controllerSeeingStripeStatus('canceled')->handleCustomerSubscriptionCreated($payload);

        $this->user->refresh();

        $this->assertSame('free', $this->user->plan);
        $this->assertNull($this->user->stripe_subscription_id);
        $this->assertDatabaseMissing('subscriptions', ['stripe_id' => 'sub_test']);
        $this->assertDatabaseMissing('plan_grants', ['user_id' => $this->user->id]);
    }

    #[Test]
    public function retried_subscription_created_grants_plan_when_still_active()
    {
        $payload = $this->subscriptionPayload();
        $payload['created'] = now()->subHours(6)->getTimestamp();

        $this->controllerSeeingStripeStatus('active')->handleCustomerSubscriptionCreated($payload);

        $this->user->refresh();

        $this->assertSame('pro', $this->user->plan);
        $this->assertSame('active', $this->user->stripe_status);
    }

    #[Test]
    public function unknown_price_does_not_grant_plan_and_logs_warning()
    {
        Log::spy();
        $this->user->update(['plan' => 'free']);

        $this->controller->handleCustomerSubscriptionCreated($this->subscriptionPayload([
            'items' => ['data' => [[
                'id' => 'si_test',
                'price' => ['id' => 'price_unknown', 'product' => 'prod_test'],
                'quantity' => 1,
            ]]],
        ]));

        $this->assertSame('free', $this->user->fresh()->plan);

        Log::shouldHaveReceived('warning')->once()->withArgs(
            fn ($message, $context) => $context === [
                'price_id' => 'price_unknown',
                'subscription_id' => 'sub_test',
            ]
        );
    }
}
