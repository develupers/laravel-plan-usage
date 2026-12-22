<?php

declare(strict_types=1);

namespace Develupers\PlanUsage\Services;

use Carbon\CarbonInterface;
use Develupers\PlanUsage\Events\QuotaExceeded;
use Develupers\PlanUsage\Events\QuotaWarning;
use Develupers\PlanUsage\Models\Feature;
use Develupers\PlanUsage\Models\Quota;
use Develupers\PlanUsage\Traits\ManagesCache;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;

class QuotaEnforcer
{
    use ManagesCache;

    protected string $quotaModel;

    protected string $featureModel;

    protected PlanManager $planManager;

    protected UsageTracker $usageTracker;

    public function __construct()
    {
        $this->quotaModel = config('plan-usage.models.quota');
        $this->featureModel = config('plan-usage.models.feature');
        $this->planManager = app('plan-usage.manager');
        $this->usageTracker = app('plan-usage.tracker');
    }

    /**
     * Validate that amount is positive.
     */
    protected function validateAmount(float $amount): void
    {
        if ($amount <= 0) {
            throw new \InvalidArgumentException('Amount must be a positive number.');
        }
    }

    /**
     * Check if a billable can use a feature
     */
    public function canUse(Model $billable, string $featureSlug, float $amount = 1): bool
    {
        $this->validateAmount($amount);
        $quota = $this->getOrCreateQuota($billable, $featureSlug);

        if (! $quota) {
            return false;
        }

        // An expired quota is reset lazily by the write path (enforce). The
        // read path must evaluate against that reset's projection — used = 0,
        // limit trued up to the current plan — WITHOUT saving, or read-only
        // checks (CheckQuota middleware) would keep rejecting requests after
        // renewal until the first consume performs the actual reset.
        if ($quota->needsReset() && $quota->feature && $quota->feature->resetsPeriodically()) {
            $quota = $quota->replicate();
            $quota->setRelation('billable', $billable);
            $quota->used = 0;
            $quota->syncLimitWithPlan();
        }

        // Unlimited quota
        if (is_null($quota->limit)) {
            return true;
        }

        // Check if adding amount would exceed limit (with grace)
        $graceAmount = $this->getGraceAmount($quota);

        return ($quota->used + $amount) <= ($quota->limit + $graceAmount);
    }

    /**
     * Enforce quota for a feature (atomic check-and-increment)
     */
    public function enforce(Model $billable, string $featureSlug, float $amount = 1): bool
    {
        $this->validateAmount($amount);

        $quota = $this->getOrCreateQuota($billable, $featureSlug);

        if (! $quota) {
            return false;
        }

        // Resolve feature before the transaction to avoid lazy-loading inside the row lock,
        // which would execute a query outside the lock's protection and break atomicity.
        $feature = $quota->feature ?? $this->featureModel::where('slug', $featureSlug)->first();

        return DB::transaction(function () use ($billable, $feature, $amount, $quota) {
            $lockedQuota = $this->quotaModel::lockForUpdate()->find($quota->id);

            if (! $lockedQuota) {
                return false;
            }

            // Check if quota needs reset under lock. Quota::reset() is the single
            // reset primitive — it also trues the limit up to the current plan
            // (prorated mid-cycle limits must not survive into a new period).
            if ($this->shouldReset($lockedQuota)) {
                $lockedQuota->setRelation('feature', $feature);
                $lockedQuota->reset();
            }

            // Unlimited quota
            if (is_null($lockedQuota->limit)) {
                $lockedQuota->increment('used', $amount);
                $this->clearQuotaCache($billable);

                return true;
            }

            // Check with grace
            $graceAmount = $this->getGraceAmount($lockedQuota);
            $effectiveLimit = $lockedQuota->limit + $graceAmount;

            if (($lockedQuota->used + $amount) > $effectiveLimit) {
                $this->dispatchExceededEvent($billable, $feature, $lockedQuota);

                return false;
            }

            $lockedQuota->increment('used', $amount);
            $this->checkWarningThreshold($billable, $feature, $lockedQuota->fresh());
            $this->clearQuotaCache($billable);

            return true;
        });
    }

    /**
     * Get or create a quota for a billable
     */
    public function getOrCreateQuota(Model $billable, string $featureSlug): ?Quota
    {
        $feature = $this->featureModel::where('slug', $featureSlug)->first();

        if (! $feature) {
            return null;
        }

        // No plan means no entitlement: an existing quota row must never
        // authorize a billable whose plan was revoked — stale rows can
        // survive a failed cleanup, and returning them here would let a
        // cancelled customer keep consuming (fail-open).
        if (empty($billable->plan_id)) {
            return null;
        }

        $plan = $this->planManager->findPlan($billable->plan_id);

        if (! $plan || ! $plan->hasFeature($featureSlug)) {
            return null;
        }

        $featureValue = $this->planManager->getFeatureValue($billable->plan_id, $featureSlug);

        // Check for an existing quota first
        $existingQuota = $this->quotaModel::query()
            ->where('billable_type', $billable->getMorphClass())
            ->where('billable_id', $billable->getKey())
            ->where('feature_id', $feature->id)
            ->first();

        if ($existingQuota) {
            return $existingQuota;
        }

        return $this->quotaModel::firstOrCreate(
            [
                'billable_type' => $billable->getMorphClass(),
                'billable_id' => $billable->getKey(),
                'feature_id' => $feature->id,
            ],
            [
                'limit' => $featureValue, // Can be null for unlimited
                'used' => 0,
                'reset_at' => $this->calculateResetTime($feature),
            ]
        );
    }

    /**
     * Get quota for a billable
     */
    public function getQuota(Model $billable, string $featureSlug): ?Quota
    {
        $feature = $this->featureModel::where('slug', $featureSlug)->first();

        if (! $feature) {
            return null;
        }

        return $this->quotaModel::query()
            ->where('billable_type', $billable->getMorphClass())
            ->where('billable_id', $billable->getKey())
            ->where('feature_id', $feature->id)
            ->first();
    }

    /**
     * Get all quotas for a billable
     */
    public function getAllQuotas(Model $billable): Collection
    {
        $cacheKey = "plan-usage.billable.{$billable->getMorphClass()}.{$billable->getKey()}.quotas";
        $tags = $this->getQuotaCacheTags($billable->getMorphClass(), $billable->getKey());

        return $this->cacheRemember($cacheKey, $tags, function () use ($billable) {
            return $this->quotaModel::query()
                ->where('billable_type', $billable->getMorphClass())
                ->where('billable_id', $billable->getKey())
                ->with('feature')
                ->get();
        }, 'quotas');
    }

    /**
     * Increment quota usage (atomic with row locking).
     *
     * @return bool Whether a quota row was actually incremented. False when the
     *              billable has no plan or the plan does not grant the feature —
     *              callers that record a charge elsewhere must not treat that
     *              as billed.
     */
    public function increment(Model $billable, string $featureSlug, float $amount = 1): bool
    {
        $this->validateAmount($amount);

        $quota = $this->getOrCreateQuota($billable, $featureSlug);

        if (! $quota) {
            Log::warning('Cannot increment quota: feature not available for billable', [
                'feature' => $featureSlug,
                'billable_type' => $billable->getMorphClass(),
                'billable_id' => $billable->getKey(),
            ]);

            return false;
        }

        // Resolve feature before the transaction to avoid lazy-loading inside the row lock.
        $feature = $quota->feature ?? $this->featureModel::where('slug', $featureSlug)->first();

        $incremented = DB::transaction(function () use ($quota, $billable, $amount, $feature): bool {
            $lockedQuota = $this->quotaModel::lockForUpdate()->find($quota->id);

            if (! $lockedQuota) {
                return false;
            }

            // Check if quota needs reset under lock (single reset primitive,
            // including the plan-limit true-up).
            if ($this->shouldReset($lockedQuota)) {
                $lockedQuota->setRelation('feature', $feature);
                $lockedQuota->reset();
            }

            $lockedQuota->increment('used', $amount);

            // Check for warning threshold
            $this->checkWarningThreshold($billable, $feature, $lockedQuota->fresh());

            return true;
        });

        // Clear cache
        $this->clearQuotaCache($billable);

        return $incremented;
    }

    /**
     * Increment a quota already selected FOR UPDATE on its connection.
     *
     * The caller must hold the lock (which we cannot verify), validate the
     * entitlement and limit, and handle any reset before calling. The returned
     * row and the original model can be compared before committing.
     */
    public function incrementLocked(Model $billable, Feature $feature, Quota $quota, float $amount = 1): Quota
    {
        $this->validateAmount($amount);

        $connection = $quota->getConnection();
        if ($connection->transactionLevel() === 0) {
            throw new \LogicException('incrementLocked requires an open transaction on the quota connection.');
        }

        if (! $quota->exists || $quota->billable_type !== $billable->getMorphClass()
            || (string) $quota->billable_id !== (string) $billable->getKey()
            || (string) $quota->feature_id !== (string) $feature->getKey()) {
            throw new \InvalidArgumentException('The quota must belong to the supplied billable and feature.');
        }

        if ($quota->needsReset()) {
            throw new \LogicException('Reset the expired quota before calling incrementLocked.');
        }

        // Guard the stored owner and period too, in case the supplied model is stale.
        $affected = $quota->newModelQuery()
            ->whereKey($quota->getKey())
            ->where('billable_type', $quota->billable_type)
            ->where('billable_id', $quota->billable_id)
            ->where('feature_id', $quota->feature_id)
            ->where('reset_at', $quota->reset_at)
            ->increment('used', $amount);

        if ($affected !== 1) {
            throw new \RuntimeException('The locked quota could not be incremented. Check the owner and reset period.');
        }

        $updated = $quota->newModelQuery()->useWritePdo()->findOrFail($quota->getKey());
        $snapshot = clone $updated;
        $connection->afterCommit(function () use ($billable, $feature, $snapshot) {
            if ($snapshot->limit !== 0.0) {
                $this->checkWarningThreshold($billable, $feature, $snapshot);
            }

            $this->clearQuotaCache($billable);
        });

        return $updated;
    }

    /**
     * Decrement quota usage (atomic, floors at 0)
     */
    public function decrement(Model $billable, string $featureSlug, float $amount = 1): void
    {
        $this->validateAmount($amount);

        $quota = $this->getQuota($billable, $featureSlug);

        if (! $quota) {
            Log::warning('Cannot decrement quota: no quota found for feature', [
                'feature' => $featureSlug,
                'billable_type' => $billable->getMorphClass(),
                'billable_id' => $billable->getKey(),
            ]);

            return;
        }

        $this->quotaModel::where('id', $quota->id)
            // CASE, not MAX(a, b): the two-argument scalar MAX exists in SQLite
            // (the test driver) but MySQL's MAX() is aggregate-only, so the
            // old form was a syntax error on every production refund.
            ->update(['used' => DB::raw(
                'CASE WHEN used - '.(float) $amount.' < 0 THEN 0 ELSE used - '.(float) $amount.' END'
            )]);

        $this->clearQuotaCache($billable);
    }

    /**
     * Reset quota for a billable (explicit/user-initiated reset)
     */
    public function reset(Model $billable, string $featureSlug): void
    {
        $quota = $this->getQuota($billable, $featureSlug);

        if (! $quota) {
            return;
        }

        // Resolve feature before the transaction to avoid lazy-loading inside the row lock.
        $feature = $quota->feature;

        DB::transaction(function () use ($quota, $feature) {
            $locked = $this->quotaModel::lockForUpdate()->find($quota->id);

            if (! $locked) {
                return;
            }

            // Explicit reset: zero usage unconditionally, but still true the
            // limit up to the current plan so a prorated mid-cycle limit does
            // not survive the reset.
            $locked->used = 0;
            $locked->reset_at = $this->calculateResetTime($feature);
            $locked->setRelation('feature', $feature);
            $locked->syncLimitWithPlan();
            $locked->save();
        });

        $quota->refresh();
        $this->clearQuotaCache($billable);
    }

    /**
     * Reset all quotas for a billable
     */
    public function resetAll(Model $billable): void
    {
        $quotas = $this->quotaModel::query()
            ->where('billable_type', $billable->getMorphClass())
            ->where('billable_id', $billable->getKey())
            ->with('feature')
            ->get();

        foreach ($quotas as $quota) {
            $quota->setRelation('billable', $billable);
            $quota->used = 0;
            $quota->reset_at = $quota->feature ? $this->calculateResetTime($quota->feature) : null;
            $quota->syncLimitWithPlan();
            $quota->save();
        }

        $this->clearQuotaCache($billable);
    }

    /**
     * Get used quota amount
     */
    public function getUsed(Model $billable, string $featureSlug): float
    {
        $quota = $this->getQuota($billable, $featureSlug);

        return $quota ? $quota->used : 0;
    }

    /**
     * Get quota limit
     */
    public function getLimit(Model $billable, string $featureSlug): ?float
    {
        $quota = $this->getQuota($billable, $featureSlug);

        return $quota ? $quota->limit : null;
    }

    /**
     * Get remaining quota
     */
    public function getRemaining(Model $billable, string $featureSlug): ?float
    {
        $quota = $this->getQuota($billable, $featureSlug);

        if (! $quota) {
            return null;
        }

        if (is_null($quota->limit)) {
            return null; // Unlimited
        }

        return max(0, $quota->limit - $quota->used);
    }

    /**
     * Get quota usage percentage
     */
    public function getUsagePercentage(Model $billable, string $featureSlug): ?float
    {
        $quota = $this->getQuota($billable, $featureSlug);

        if (! $quota || is_null($quota->limit)) {
            return null;
        }

        if ($quota->limit == 0) {
            return 100.0;
        }

        return round(($quota->used / $quota->limit) * 100, 2);
    }

    /**
     * Check if quota should be reset
     */
    protected function shouldReset(Quota $quota): bool
    {
        if (! $quota->reset_at) {
            return false;
        }

        return Carbon::parse($quota->reset_at)->isPast();
    }

    /**
     * Reset a quota (atomic with row locking)
     */
    protected function resetQuota(Quota $quota): void
    {
        // Resolve feature before the transaction to avoid lazy-loading inside the row lock.
        $feature = $quota->feature;

        DB::transaction(function () use ($quota, $feature) {
            $locked = $this->quotaModel::lockForUpdate()->find($quota->id);

            if (! $locked) {
                return;
            }

            // Re-check under lock — another process may have already reset
            if (! $this->shouldReset($locked)) {
                return;
            }

            $locked->setRelation('feature', $feature);
            $locked->reset();
        });

        $quota->refresh();
    }

    /**
     * Calculate the next reset time
     */
    protected function calculateResetTime(Feature $feature): ?CarbonInterface
    {
        if (! $feature->reset_period) {
            return null;
        }

        return $feature->reset_period->getNextResetDate();
    }

    /**
     * Get grace amount for soft limits
     */
    protected function getGraceAmount(Quota $quota): float
    {
        if (! config('plan-usage.quota.soft_limit', false)) {
            return 0;
        }

        $gracePercentage = config('plan-usage.quota.grace_percentage', 10);

        if (is_null($quota->limit)) {
            return 0;
        }

        return $quota->limit * ($gracePercentage / 100);
    }

    /**
     * Check if warning threshold is reached
     */
    protected function checkWarningThreshold(Model $billable, Feature $feature, Quota $quota): void
    {
        if (is_null($quota->limit)) {
            return;
        }

        $warningThresholds = config('plan-usage.quota.warning_thresholds', [80, 100]);
        $usagePercentage = ($quota->used / $quota->limit) * 100;

        // Check the highest crossed threshold (sort descending)
        rsort($warningThresholds);

        foreach ($warningThresholds as $threshold) {
            if ($usagePercentage >= $threshold) {
                if ($this->shouldTriggerOnce()) {
                    $cacheKey = $this->getEventCacheKey($billable, $feature, "warning:{$threshold}");

                    if (Cache::has($cacheKey)) {
                        break;
                    }

                    Cache::put($cacheKey, true, $this->getEventCacheTtl($quota));
                }

                Event::dispatch(new QuotaWarning($billable, $feature, (int) $usagePercentage, $quota));
                break;
            }
        }
    }

    /**
     * Dispatch quota exceeded event with optional deduplication.
     */
    protected function dispatchExceededEvent(Model $billable, Feature $feature, Quota $quota): void
    {
        if ($this->shouldTriggerOnce()) {
            $cacheKey = $this->getEventCacheKey($billable, $feature, 'exceeded');

            if (Cache::has($cacheKey)) {
                return;
            }

            Cache::put($cacheKey, true, $this->getEventCacheTtl($quota));
        }

        Event::dispatch(new QuotaExceeded($billable, $feature, $quota));
    }

    /**
     * Check if events should only fire once per billing period.
     */
    protected function shouldTriggerOnce(): bool
    {
        return (bool) config('plan-usage.quota.trigger_once', false);
    }

    /**
     * Build a cache key for event deduplication.
     */
    protected function getEventCacheKey(Model $billable, Feature $feature, string $eventType): string
    {
        return "plan-usage.event.{$billable->getMorphClass()}.{$billable->getKey()}.{$feature->slug}.{$eventType}";
    }

    /**
     * Get TTL for event deduplication cache. Uses quota reset_at or falls back to 24 hours.
     */
    protected function getEventCacheTtl(Quota $quota): \DateTimeInterface|int
    {
        if ($quota->reset_at) {
            return Carbon::parse($quota->reset_at);
        }

        return 86400; // 24 hours fallback
    }

    /**
     * Clear quota cache for a billable
     */
    public function clearQuotaCache(Model $billable): void
    {
        if (! $this->isCacheEnabled()) {
            return;
        }

        // Clear using tags if supported
        if ($this->supportsCacheTags()) {
            $tags = $this->getQuotaCacheTags($billable->getMorphClass(), $billable->getKey());
            $this->cacheFlushTags($tags);
        } else {
            // Fallback to manual clearing
            $cacheKey = "plan-usage.billable.{$billable->getMorphClass()}.{$billable->getKey()}.quotas";
            Cache::forget($cacheKey);
        }
    }

    /**
     * Sync quotas with plan features
     */
    public function syncWithPlan(Model $billable): void
    {
        if (! isset($billable->plan_id)) {
            return;
        }

        $planFeatures = $this->planManager->getPlanFeatures($billable->plan_id);

        foreach ($planFeatures as $planFeature) {
            $quota = $this->getOrCreateQuota($billable, $planFeature->feature->slug);

            if ($quota && $quota->limit != $planFeature->value) {
                $quota->limit = is_numeric($planFeature->value) ? (float) $planFeature->value : null;
                $quota->save();
            }
        }

        $this->clearQuotaCache($billable);
    }
}
