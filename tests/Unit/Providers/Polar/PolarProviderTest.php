<?php

declare(strict_types=1);

use Danestves\LaravelPolar\Billable as PolarBillable;
use Danestves\LaravelPolar\Checkout;
use Danestves\LaravelPolar\Customer;
use Danestves\LaravelPolar\LaravelPolar;
use Develupers\PlanUsage\Contracts\Billable;
use Develupers\PlanUsage\Contracts\BillingProvider;
use Develupers\PlanUsage\Enums\Interval;
use Develupers\PlanUsage\Enums\SubscriptionChangeTiming;
use Develupers\PlanUsage\Models\Plan;
use Develupers\PlanUsage\Models\PlanPrice;
use Develupers\PlanUsage\Providers\Polar\PolarCheckoutSession;
use Develupers\PlanUsage\Providers\Polar\PolarProvider;
use Develupers\PlanUsage\Traits\HasPlanFeatures;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Polar\Models\Components;
use Polar\Models\Components\SubscriptionProrationBehavior;

class TestablePolarProvider extends PolarProvider
{
    public function behavior(SubscriptionChangeTiming $timing): SubscriptionProrationBehavior
    {
        return $this->subscriptionProrationBehavior($timing);
    }

    public function createRequest(
        Plan $plan,
        PlanPrice $planPrice
    ): Components\ProductCreateOneTime|Components\ProductCreateRecurring {
        return $this->productCreateRequest($plan, $planPrice);
    }

    public function updateRequest(Plan $plan, PlanPrice $planPrice): Components\ProductUpdate
    {
        return $this->productUpdateRequest($plan, $planPrice);
    }
}

/**
 * Records the product calls syncProducts() would send to Polar, so a real
 * (non dry-run) sync can be exercised without the SDK reaching the network.
 */
class RecordingPolarProvider extends PolarProvider
{
    /** @var list<array{price_id: int, request: Components\ProductCreateOneTime|Components\ProductCreateRecurring}> */
    public array $created = [];

    /** @var list<array{product_id: string, price_id: int}> */
    public array $updated = [];

    /** @var list<int> plan price ids whose create call fails */
    public array $failingPriceIds = [];

    protected function createProduct(Model $plan, PlanPrice $planPrice): string
    {
        if (in_array($planPrice->id, $this->failingPriceIds, true)) {
            throw new RuntimeException('Polar rejected the product.');
        }

        $this->created[] = [
            'price_id' => $planPrice->id,
            'request' => $this->productCreateRequest($plan, $planPrice),
        ];

        return 'prod_created_'.$planPrice->id;
    }

    protected function updateProduct(string $productId, Model $plan, PlanPrice $planPrice): void
    {
        $this->updated[] = ['product_id' => $productId, 'price_id' => $planPrice->id];
    }
}

class PolarProviderTestBillable extends Model implements Billable
{
    use HasPlanFeatures;
    use PolarBillable;

    public $timestamps = false;

    protected $table = 'test_billables';

    protected $guarded = [];

    public function polarName(): ?string
    {
        return 'Polar Tester';
    }

    public function polarEmail(): ?string
    {
        return 'polar@example.com';
    }
}

beforeEach(function () {
    config()->set('plan-usage.billing.provider', 'polar');
    config()->set('plan-usage.models.billable', PolarProviderTestBillable::class);
    $this->provider = new PolarProvider;
});

it('implements the provider contract with Polar identifiers', function () {
    expect($this->provider)->toBeInstanceOf(BillingProvider::class)
        ->and($this->provider->name())->toBe('polar')
        ->and($this->provider->getCustomerIdColumn())->toBe('polar_id')
        ->and($this->provider->getPriceIdColumn())->toBe('polar_product_id')
        ->and($this->provider->getProductIdColumn())->toBe('polar_product_id')
        ->and($this->provider->isInstalled())->toBeTrue();
});

it('resolves Polar from the package billing provider binding', function () {
    app()->forgetInstance(BillingProvider::class);

    expect(app(BillingProvider::class))->toBeInstanceOf(PolarProvider::class);
});

it('creates one Polar checkout product for the selected plan price', function () {
    $billable = PolarProviderTestBillable::query()->create();

    $session = $this->provider->createCheckoutSession($billable, 'prod_monthly', [
        'subscription_name' => 'primary',
        'success_url' => 'https://example.com/billing/success',
        'cancel_url' => 'https://example.com/billing',
        'metadata' => ['plan_price_id' => 10],
        'customer_metadata' => ['account_kind' => 'team'],
        'allow_promotion_codes' => false,
    ]);

    $checkout = $session->getProviderCheckout();
    $products = new ReflectionProperty($checkout, 'products');
    $successUrl = new ReflectionProperty($checkout, 'successUrl');
    $returnUrl = new ReflectionProperty($checkout, 'returnUrl');
    $metadata = new ReflectionProperty($checkout, 'metadata');
    $customerMetadata = new ReflectionProperty($checkout, 'customerMetadata');
    $allowDiscountCodes = new ReflectionProperty($checkout, 'allowDiscountCodes');

    expect($session)->toBeInstanceOf(PolarCheckoutSession::class)
        ->and($checkout)->toBeInstanceOf(Checkout::class)
        ->and($products->getValue($checkout))->toBe(['prod_monthly'])
        ->and($successUrl->getValue($checkout))->toBe('https://example.com/billing/success')
        ->and($returnUrl->getValue($checkout))->toBe('https://example.com/billing')
        ->and($metadata->getValue($checkout))->toBe(['plan_price_id' => 10])
        ->and($customerMetadata->getValue($checkout))->toMatchArray([
            'billable_id' => (string) $billable->getKey(),
            'billable_type' => PolarProviderTestBillable::class,
            'subscription_type' => 'primary',
            'account_kind' => 'team',
        ])
        ->and($allowDiscountCodes->getValue($checkout))->toBeFalse();
});

it('pins the checkout to an existing Polar customer', function () {
    // Without the pin, a re-subscribe (or a checkout after a billing-email
    // change) creates a SECOND Polar customer for the same billable; the
    // local polar_customers row keeps the first polar_id, stranding the
    // portal and invoices on the old customer.
    $billable = PolarProviderTestBillable::query()->create();
    Customer::query()->create([
        'billable_type' => $billable->getMorphClass(),
        'billable_id' => $billable->getKey(),
        'polar_id' => 'customer_polar_existing',
    ]);

    $session = $this->provider->createCheckoutSession($billable, 'prod_monthly');

    $checkout = $session->getProviderCheckout();
    $customerId = new ReflectionProperty($checkout, 'customerId');

    expect($customerId->getValue($checkout))->toBe('customer_polar_existing');
});

it('leaves the checkout customer unpinned for first-time billables', function () {
    $billable = PolarProviderTestBillable::query()->create();

    $session = $this->provider->createCheckoutSession($billable, 'prod_monthly');

    $checkout = $session->getProviderCheckout();
    $customerId = new ReflectionProperty($checkout, 'customerId');

    expect($customerId->getValue($checkout))->toBeNull();
});

it('resolves billables through the canonical Polar customer table', function () {
    $billable = PolarProviderTestBillable::query()->create();
    Customer::query()->create([
        'billable_type' => $billable->getMorphClass(),
        'billable_id' => $billable->getKey(),
        'polar_id' => 'customer_polar_123',
    ]);

    $resolved = $this->provider->findBillableByCustomerId('customer_polar_123');

    expect($resolved)->toBeInstanceOf(PolarProviderTestBillable::class)
        ->and($resolved?->getKey())->toBe($billable->getKey());
});

it('dry runs one Polar product per plan price', function () {
    $plan = Plan::factory()->create(['slug' => 'growth']);
    $plan->prices()->delete();
    PlanPrice::factory()->for($plan)->create([
        'interval' => Interval::MONTH,
        'polar_product_id' => null,
    ]);
    PlanPrice::factory()->for($plan)->create([
        'interval' => Interval::YEAR,
        'polar_product_id' => 'prod_yearly',
    ]);

    $result = $this->provider->syncProducts([$plan->load('prices')], ['dry_run' => true]);

    expect($result['created'])->toHaveCount(1)
        ->and($result['updated'])->toHaveCount(1)
        ->and($result['errors'])->toBeEmpty()
        ->and($result['created'][0]['interval'])->toBe('month')
        ->and($result['updated'][0]['interval'])->toBe('year');
});

/**
 * A plan with a monthly and a yearly price, neither pushed to Polar yet.
 *
 * @return array{0: Plan, 1: PlanPrice, 2: PlanPrice}
 */
function unpushedPolarPlan(array $planAttributes = []): array
{
    $plan = Plan::factory()->create($planAttributes);
    $plan->prices()->delete();
    $monthly = PlanPrice::factory()->for($plan)->create(['interval' => Interval::MONTH, 'polar_product_id' => null]);
    $yearly = PlanPrice::factory()->for($plan)->create(['interval' => Interval::YEAR, 'polar_product_id' => null]);

    return [$plan->load('prices'), $monthly, $yearly];
}

it('creates one Polar product per plan price and saves each id back', function () {
    config()->set('polar.access_token', 'polar_test_token');
    [$plan, $monthly, $yearly] = unpushedPolarPlan();
    $provider = new RecordingPolarProvider;

    $result = $provider->syncProducts([$plan]);

    expect($result['errors'])->toBeEmpty()
        ->and($result['created'])->toHaveCount(2)
        ->and(array_column($provider->created, 'price_id'))->toEqualCanonicalizing([$monthly->id, $yearly->id])
        ->and($monthly->fresh()->polar_product_id)->toBe('prod_created_'.$monthly->id)
        ->and($yearly->fresh()->polar_product_id)->toBe('prod_created_'.$yearly->id);
});

it('pushes a lifetime price as a one-time product without a trial', function () {
    config()->set('polar.access_token', 'polar_test_token');
    $plan = Plan::factory()->create(['is_lifetime' => true, 'trial_days' => 14]);
    $plan->prices()->delete();
    $lifetime = PlanPrice::factory()->for($plan)->create([
        'interval' => Interval::LIFETIME,
        'price' => 299,
        'currency' => 'USD',
        'polar_product_id' => null,
    ]);
    $provider = new RecordingPolarProvider;

    $result = $provider->syncProducts([$plan->load('prices')]);

    expect($result['errors'])->toBeEmpty()
        ->and($provider->created)->toHaveCount(1)
        ->and($provider->created[0]['request'])->toBeInstanceOf(Components\ProductCreateOneTime::class)
        ->and($provider->created[0]['request']->prices[0]->priceAmount)->toBe(29900)
        ->and($lifetime->fresh()->polar_product_id)->toBe('prod_created_'.$lifetime->id)
        ->and((new TestablePolarProvider)->updateRequest($plan, $lifetime)->trialIntervalCount)->toBeNull();
});

it('creates nothing on a second run, and only updates when forced', function () {
    config()->set('polar.access_token', 'polar_test_token');
    [$plan, $monthly, $yearly] = unpushedPolarPlan();
    (new RecordingPolarProvider)->syncProducts([$plan]);

    $rerun = new RecordingPolarProvider;
    $rerunResult = $rerun->syncProducts([$plan->fresh()->load('prices')]);

    $forced = new RecordingPolarProvider;
    $forcedResult = $forced->syncProducts([$plan->fresh()->load('prices')], ['force' => true]);

    expect($rerun->created)->toBeEmpty()
        ->and($rerun->updated)->toBeEmpty()
        ->and($rerunResult['created'])->toBeEmpty()
        ->and($rerunResult['updated'])->toHaveCount(2)
        ->and($forced->created)->toBeEmpty()
        ->and($forced->updated)->toEqualCanonicalizing([
            ['product_id' => 'prod_created_'.$monthly->id, 'price_id' => $monthly->id],
            ['product_id' => 'prod_created_'.$yearly->id, 'price_id' => $yearly->id],
        ])
        ->and($forcedResult['errors'])->toBeEmpty()
        ->and($monthly->fresh()->polar_product_id)->toBe('prod_created_'.$monthly->id);
});

it('reports a price Polar rejects and still pushes the others', function () {
    config()->set('polar.access_token', 'polar_test_token');
    [$plan, $monthly, $yearly] = unpushedPolarPlan(['slug' => 'growth']);
    // The rejected price goes first, so the yearly push proves the sync carried on.
    $plan->setRelation('prices', $plan->prices->sortBy(fn (PlanPrice $price): int => $price->is($monthly) ? 0 : 1)->values());
    $provider = new RecordingPolarProvider;
    $provider->failingPriceIds = [$monthly->id];

    $result = $provider->syncProducts([$plan]);

    expect($result['errors'])->toHaveCount(1)
        ->and($result['errors'][0])->toMatchArray([
            'plan' => 'growth',
            'plan_price_id' => $monthly->id,
            'error' => 'Polar rejected the product.',
        ])
        ->and($monthly->fresh()->polar_product_id)->toBeNull()
        ->and($yearly->fresh()->polar_product_id)->toBe('prod_created_'.$yearly->id);
});

it('refuses a real push without an access token and sends nothing', function () {
    config()->set('polar.access_token', null);
    config()->set('plan-usage.polar.access_token', null);
    [$plan, $monthly] = unpushedPolarPlan();
    $provider = new RecordingPolarProvider;

    $result = $provider->syncProducts([$plan]);

    expect($result['errors'])->toHaveCount(1)
        ->and($result['errors'][0]['error'])->toContain('access token not configured')
        ->and($provider->created)->toBeEmpty()
        ->and($monthly->fresh()->polar_product_id)->toBeNull();
});

it('maps local price and trial changes into Polar product requests', function () {
    $plan = Plan::factory()->create([
        'name' => 'Growth',
        'trial_days' => 14,
    ]);
    $planPrice = $plan->defaultPrice()->firstOrFail();
    $planPrice->update([
        'price' => 49.95,
        'currency' => 'USD',
        'interval' => Interval::MONTH,
    ]);
    $provider = new TestablePolarProvider;

    $createRequest = $provider->createRequest($plan, $planPrice);
    $updateRequest = $provider->updateRequest($plan, $planPrice);

    expect($createRequest)->toBeInstanceOf(Components\ProductCreateRecurring::class)
        ->and($createRequest->recurringInterval)->toBe(Components\SubscriptionRecurringInterval::Month)
        ->and($createRequest->trialInterval)->toBe(Components\TrialInterval::Day)
        ->and($createRequest->trialIntervalCount)->toBe(14)
        ->and($createRequest->prices[0])->toBeInstanceOf(Components\ProductPriceFixedCreate::class)
        ->and($createRequest->prices[0]->priceAmount)->toBe(4995)
        ->and($updateRequest->prices[0])->toBeInstanceOf(Components\ProductPriceFixedCreate::class)
        ->and($updateRequest->prices[0]->priceAmount)->toBe(4995)
        ->and($updateRequest->trialIntervalCount)->toBe(14);
});

it('finds plan prices by Polar product id', function () {
    $planPrice = PlanPrice::factory()->create([
        'polar_product_id' => 'prod_lookup',
    ]);

    expect(PlanPrice::findByProviderPriceId('prod_lookup')?->is($planPrice))->toBeTrue()
        ->and($planPrice->getProviderPriceId())->toBe('prod_lookup');

    $planPrice->setProviderPriceId('prod_updated');

    expect($planPrice->polar_product_id)->toBe('prod_updated');
});

it('maps immediate upgrades and scheduled downgrades to Polar proration behaviors', function () {
    $provider = new TestablePolarProvider;

    expect($provider->behavior(SubscriptionChangeTiming::Immediate))
        ->toBe(SubscriptionProrationBehavior::Invoice)
        ->and($provider->behavior(SubscriptionChangeTiming::NextPeriod))
        ->toBe(SubscriptionProrationBehavior::NextPeriod);
});

it('clears Polar pending updates through the current API', function () {
    Http::preventStrayRequests();
    Http::fake([
        'https://sandbox-api.polar.sh/v1/subscriptions/sub_pending_123' => Http::response([
            'id' => 'sub_pending_123',
        ]),
    ]);
    config()->set('polar.access_token', 'polar_test_token');
    config()->set('polar.server', 'sandbox');
    $billable = PolarProviderTestBillable::query()->create();
    $billable->subscriptions()->create([
        'type' => 'default',
        'polar_id' => 'sub_pending_123',
        'status' => 'active',
        'product_id' => 'prod_current',
    ]);

    $this->provider->cancelPendingSubscriptionChange($billable);

    Http::assertSent(fn ($request) => $request->method() === 'PATCH'
        && $request->url() === 'https://sandbox-api.polar.sh/v1/subscriptions/sub_pending_123'
        && array_key_exists('pending_update', $request->data())
        && $request['pending_update'] === null);
});

it('reports support for both immediate and next-period plan change timings', function () {
    expect($this->provider->supportsTiming(SubscriptionChangeTiming::Immediate))->toBeTrue()
        ->and($this->provider->supportsTiming(SubscriptionChangeTiming::NextPeriod))->toBeTrue();
});

class RenamedPolarCustomer extends Customer
{
    protected $table = 'renamed_customers';
}

class SoftDeletablePolarBillable extends Model implements Billable
{
    use HasPlanFeatures;
    use PolarBillable;
    use SoftDeletes;

    public $timestamps = false;

    protected $table = 'soft_deletable_billables';

    protected $guarded = [];
}

class ScheduledCancellationPolarProvider extends PolarProvider
{
    /** @var array<string, mixed> */
    public array $syncAttributes = [];

    public ?string $cancelledSubscriptionId = null;

    protected function scheduleCancellationAtPeriodEnd(string $subscriptionId): array
    {
        $this->cancelledSubscriptionId = $subscriptionId;

        return $this->syncAttributes;
    }
}

afterEach(function () {
    LaravelPolar::useCustomerModel(Customer::class);
});

it('resolves the billable through the registered customer model', function () {
    Schema::create('renamed_customers', function ($table) {
        $table->id();
        $table->morphs('billable');
        $table->string('polar_id')->nullable()->unique();
        $table->timestamp('trial_ends_at')->nullable();
        $table->timestamps();
    });
    LaravelPolar::useCustomerModel(RenamedPolarCustomer::class);

    $billable = PolarProviderTestBillable::query()->create([]);
    RenamedPolarCustomer::query()->create([
        'billable_type' => $billable->getMorphClass(),
        'billable_id' => $billable->getKey(),
        'polar_id' => 'customer_renamed_1',
    ]);

    $resolved = $this->provider->findBillableByCustomerId('customer_renamed_1');

    expect($resolved)->toBeInstanceOf(PolarProviderTestBillable::class)
        ->and($resolved->is($billable))->toBeTrue();
});

it('resolves a soft deleted billable for late provider events', function () {
    Schema::create('soft_deletable_billables', function ($table) {
        $table->id();
        $table->foreignId('plan_id')->nullable();
        $table->foreignId('plan_price_id')->nullable();
        $table->timestamp('plan_changed_at')->nullable();
        $table->softDeletes();
    });

    $billable = SoftDeletablePolarBillable::query()->create([]);
    Customer::query()->create([
        'billable_type' => $billable->getMorphClass(),
        'billable_id' => $billable->getKey(),
        'polar_id' => 'customer_trashed_1',
    ]);
    $billable->delete();

    $resolved = $this->provider->findBillableByCustomerId('customer_trashed_1');

    expect($resolved)->toBeInstanceOf(SoftDeletablePolarBillable::class)
        ->and($resolved->trashed())->toBeTrue();
});

it('persists the scheduled end date on a period-end cancellation', function () {
    $periodEnd = now()->addMonth()->startOfSecond();
    $billable = PolarProviderTestBillable::query()->create([]);
    $subscription = $billable->subscriptions()->create([
        'type' => 'default',
        'polar_id' => 'sub_cancel_sync_1',
        'status' => 'active',
        'product_id' => 'product_cancel_sync',
        'current_period_end' => $periodEnd,
    ]);

    $provider = new ScheduledCancellationPolarProvider;
    $provider->syncAttributes = [
        'status' => 'active',
        'product_id' => 'product_cancel_sync',
        'current_period_end' => $periodEnd,
        'trial_end' => null,
        'ends_at' => $periodEnd,
    ];

    $provider->cancelSubscription($billable, immediately: false);

    $subscription->refresh();

    expect($provider->cancelledSubscriptionId)->toBe('sub_cancel_sync_1')
        ->and($subscription->ends_at)->not->toBeNull()
        ->and($subscription->ends_at->equalTo($periodEnd))->toBeTrue()
        ->and($subscription->status->value)->toBe('active');
});
