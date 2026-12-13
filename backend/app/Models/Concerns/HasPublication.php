<?php

namespace App\Models\Concerns;

use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;

/**
 * The lifecycle shared by notices and announcements: draft, published, unpublished, archived (and,
 * for notices, resolved),
 * with optional scheduling (`publish_at`) and expiry (`expires_at`).
 *
 * `status` is what an administrator decided. `phase()` is what recipients would experience now:
 * a published item can be scheduled (not yet visible), live, or expired.
 */
trait HasPublication
{
    public const DRAFT = 'draft';

    public const PUBLISHED = 'published';

    public const UNPUBLISHED = 'unpublished';

    public const ARCHIVED = 'archived';

    /** Notices only: the matter the notice raised is dealt with. The student can still read it as history. */
    public const RESOLVED = 'resolved';

    public const SCHEDULED = 'scheduled';

    public const LIVE = 'live';

    public const EXPIRED = 'expired';

    /** @var list<string> */
    public const PHASES = [
        self::DRAFT, self::SCHEDULED, self::LIVE, self::EXPIRED, self::UNPUBLISHED, self::RESOLVED, self::ARCHIVED,
    ];

    public function phase(?CarbonInterface $now = null): string
    {
        $now ??= now();

        if ($this->status !== self::PUBLISHED) {
            return (string) $this->status;
        }

        if ($this->expires_at !== null && $this->expires_at->lte($now)) {
            return self::EXPIRED;
        }

        if ($this->publish_at !== null && $this->publish_at->gt($now)) {
            return self::SCHEDULED;
        }

        return self::LIVE;
    }

    /**
     * Whether recipients could ever have seen this item. Publishing a future-dated item only
     * schedules it: until its start time passes (or it is unpublished before then) nobody has seen
     * it, so it may still be corrected or deleted. `published_at` is the first time it was
     * published, which is not the same thing.
     */
    public function wasEverLive(?CarbonInterface $now = null): bool
    {
        if ($this->published_at === null) {
            return false;
        }

        $startedAt = $this->publish_at ?? $this->published_at;

        return $startedAt->lte($this->unpublished_at ?? ($now ?? now()));
    }

    /** Whether a status change is one of the allowed moves. */
    public function canMoveTo(string $status): bool
    {
        return match ($status) {
            // A resolved notice can be published again when the matter comes back.
            self::PUBLISHED => in_array($this->status, [self::DRAFT, self::UNPUBLISHED, self::RESOLVED], true),
            self::UNPUBLISHED, self::RESOLVED => $this->status === self::PUBLISHED,
            self::ARCHIVED => $this->status !== self::ARCHIVED,
            default => false,
        };
    }

    /** Narrows a query to one phase, using the same rules as phase(). */
    public function scopeInPhase(Builder $query, string $phase): Builder
    {
        $now = now();
        $table = $this->getTable();

        return match ($phase) {
            self::DRAFT, self::UNPUBLISHED, self::RESOLVED, self::ARCHIVED => $query->where("{$table}.status", $phase),
            self::SCHEDULED => $query->where("{$table}.status", self::PUBLISHED)
                ->where("{$table}.publish_at", '>', $now)
                ->where(fn ($q) => $q->whereNull("{$table}.expires_at")->orWhere("{$table}.expires_at", '>', $now)),
            self::EXPIRED => $query->where("{$table}.status", self::PUBLISHED)
                ->whereNotNull("{$table}.expires_at")->where("{$table}.expires_at", '<=', $now),
            self::LIVE => $query->where("{$table}.status", self::PUBLISHED)
                ->where(fn ($q) => $q->whereNull("{$table}.publish_at")->orWhere("{$table}.publish_at", '<=', $now))
                ->where(fn ($q) => $q->whereNull("{$table}.expires_at")->orWhere("{$table}.expires_at", '>', $now)),
            default => $query,
        };
    }
}
