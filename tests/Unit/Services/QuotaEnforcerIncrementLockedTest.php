<?php

declare(strict_types=1);

use Develupers\PlanUsage\Events\QuotaWarning;
use Develupers\PlanUsage\Models\Feature;
use Develupers\PlanUsage\Models\Plan;
use Develupers\PlanUsage\Models\Quota;
use Develupers\PlanUsage\Services\QuotaEnforcer;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;

beforeEach(function () {
    config(['plan-usage.quota.trigger_once' => true, 'plan-usage.quota.warning_thresholds' => [80, 100]]);
    Event::fake([QuotaWarning::class]);

    $this->enforcer = new QuotaEnforcer;
    $this->feature = Feature::factory()->quota()->create(['slug' => 'api-calls']);
    $plan = Plan::factory()->create();
    $plan->features()->attach($this->feature->id, ['value' => '100']);
    $this->billable = createBillable(['plan_id' => $plan->id]);
    $this->quota = Quota::create([
        'billable_type' => $this->billable->getMorphClass(),
        'billable_id' => $this->billable->getKey(),
        'feature_id' => $this->feature->id,
        'used' => 79,
        'limit' => 100,
        'reset_at' => now()->addDay(),
    ]);

    $owner = "{$this->billable->getMorphClass()}.{$this->billable->getKey()}";
    $this->quotaKey = "plan-usage.billable.{$owner}.quotas";
    $this->warningKey = "plan-usage.event.{$owner}.api-calls.warning:80";
    $this->lockQuota = fn () => Quota::lockForUpdate()->findOrFail($this->quota->id);
});

it('increments in SQL and returns the stored delta and period in two statements', function () {
    DB::transaction(function () {
        $before = ($this->lockQuota)();
        DB::enableQueryLog();
        DB::flushQueryLog();
        $after = $this->enforcer->incrementLocked($this->billable, $this->feature, $before, 1.25);
        $queries = DB::getQueryLog();
        DB::disableQueryLog();

        expect($queries)->toHaveCount(2)
            ->and($queries[0]['query'])->toMatch('/^update .*used. = .used. \+ 1\.25/i')
            ->and($queries[1]['query'])->toMatch('/^select .*quotas/i')
            ->and($after->is($before))->toBeTrue()
            ->and($after->used - $before->used)->toBe(1.25)
            ->and($after->getRawOriginal('reset_at'))->toBe($before->getRawOriginal('reset_at'))
            ->and($after->getRawOriginal())->toBe($before->fresh()->getRawOriginal());
    });
});

it('leaves usage, cached quotas and warning deduplication untouched on rollback', function () {
    Cache::put($this->quotaKey, 'cached');
    DB::beginTransaction();
    $after = $this->enforcer->incrementLocked($this->billable, $this->feature, ($this->lockQuota)());
    expect($after->used)->toBe(80.0);
    DB::rollBack();

    expect($this->quota->fresh()->used)->toBe(79.0)
        ->and(Cache::get($this->quotaKey))->toBe('cached')
        ->and(Cache::has($this->warningKey))->toBeFalse();
    Event::assertNotDispatched(QuotaWarning::class);
});

it('matches increment warnings and clears cache only after the outer commit', function () {
    $this->enforcer->increment($this->billable, $this->feature->slug, 3);
    $expected = Event::dispatched(QuotaWarning::class)->sole()[0];
    $this->quota->refresh()->update(['used' => 79]);
    Cache::forget($this->warningKey);
    Cache::put($this->quotaKey, 'cached');
    Event::fake([QuotaWarning::class]);

    DB::transaction(function () {
        DB::transaction(function () {
            $this->enforcer->incrementLocked($this->billable, $this->feature, ($this->lockQuota)(), 3);
        });

        Event::assertNotDispatched(QuotaWarning::class);
        expect(Cache::get($this->quotaKey))->toBe('cached')
            ->and(Cache::has($this->warningKey))->toBeFalse();
    });

    Event::assertDispatchedTimes(QuotaWarning::class, 1);
    $actual = Event::dispatched(QuotaWarning::class)->sole()[0];
    expect($actual->threshold)->toBe($expected->threshold)
        ->and($actual->quota->is($expected->quota))->toBeTrue()
        ->and($actual->quota->used)->toBe($expected->quota->used)
        ->and($actual->feature->is($expected->feature))->toBeTrue()
        ->and($actual->billable)->toBe($expected->billable)
        ->and(Cache::has($this->quotaKey))->toBeFalse()
        ->and(Cache::has($this->warningKey))->toBeTrue();

    DB::transaction(fn () => $this->enforcer->incrementLocked($this->billable, $this->feature, ($this->lockQuota)()));
    Event::assertDispatchedTimes(QuotaWarning::class, 1);
});

it('requires a transaction on the quota connection even when the default connection is transacting', function () {
    $quota = (clone $this->quota)->setConnection('sqlite_cache');
    expect(fn () => $this->enforcer->incrementLocked($this->billable, $this->feature, $quota))
        ->toThrow(LogicException::class, 'open transaction')
        ->and($this->quota->fresh()->used)->toBe(79.0);
});

it('refuses invalid amounts, mismatched ownership and overdue resets without writing', function (string $case) {
    $billable = $this->billable;
    $feature = $this->feature;
    $amount = 1;
    match ($case) {
        'zero' => $amount = 0,
        'negative' => $amount = -1,
        'type' => $billable = createBillable(['id' => $billable->getKey(), 'morph_class' => 'Other']),
        'id' => $billable = createBillable(['id' => $billable->getKey() + 1]),
        'feature' => $feature = Feature::factory()->create(),
        'expired' => $this->quota->update(['reset_at' => now()->subDay()]),
    };

    DB::transaction(function () use ($case, $billable, $feature, $amount) {
        $quota = ($this->lockQuota)();
        expect(fn () => $this->enforcer->incrementLocked($billable, $feature, $quota, $amount))
            ->toThrow($case === 'expired' ? LogicException::class : InvalidArgumentException::class)
            ->and($quota->fresh()->getRawOriginal())->toBe($quota->getRawOriginal());
    });
    Event::assertNotDispatched(QuotaWarning::class);
})->with(['zero', 'negative', 'type', 'id', 'feature', 'expired']);

it('increments unlimited and zero limits without percentage warnings', function (?float $limit) {
    $this->quota->update(['limit' => $limit, 'reset_at' => null]);
    Cache::put($this->quotaKey, 'cached');
    $after = DB::transaction(fn () => $this->enforcer->incrementLocked($this->billable, $this->feature, ($this->lockQuota)()));

    expect($after->used)->toBe(80.0)
        ->and($after->reset_at)->toBeNull()
        ->and(Cache::has($this->quotaKey))->toBeFalse();
    Event::assertNotDispatched(QuotaWarning::class);
})->with([null, 0.0]);
