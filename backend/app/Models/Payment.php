<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class Payment extends Model
{
    public const PENDING = 'pending';

    public const SUCCESSFUL = 'successful';

    public const FAILED = 'failed';

    /** The states the database allows. There is no refunded or reversed state. */
    public const STATUSES = [self::PENDING, self::SUCCESSFUL, self::FAILED];

    public $incrementing = false;

    protected $keyType = 'string';

    protected $hidden = [
        'paystack_response',
        'verify_token_hash',
        'payment_url',
    ];

    protected $casts = [
        'amount' => 'float',
        'paystack_response' => 'array',
        'verified_at' => 'datetime',
    ];

    public function student(): BelongsTo
    {
        return $this->belongsTo(User::class, 'student_id');
    }

    public function course(): BelongsTo
    {
        return $this->belongsTo(Course::class);
    }

    /** The installments this payment paid (#18). */
    public function allocations(): HasMany
    {
        return $this->hasMany(PaymentAllocation::class);
    }

    /** The enrolment this payment is for (#18). Empty only for payments with no matching enrolment. */
    public function enrollment(): BelongsTo
    {
        return $this->belongsTo(Enrollment::class);
    }

    /** Refunds recorded against this payment (#44). The payment row itself never changes. */
    public function refunds(): HasMany
    {
        return $this->hasMany(PaymentRefund::class);
    }

    public function reviews(): HasMany
    {
        // `created_at` has one-second precision, so reviews made in the same second are ordered by
        // their time-ordered UUID: the order is the same every time the page is loaded.
        return $this->hasMany(PaymentReview::class)->latest('created_at')->latest('id');
    }

    public function latestReview(): HasOne
    {
        return $this->hasOne(PaymentReview::class)->latestOfMany(['created_at', 'id']);
    }

    /** The amount in minor units, from the legacy decimal when the minor column was never filled. */
    public function amountMinor(): int
    {
        return (int) ($this->amount_minor ?? round(((float) $this->amount) * 100));
    }

    /**
     * Adds the refunded total to each row (refunds_sum_amount_minor), so netMinor() needs no query.
     * A no-op before the refunds table exists.
     */
    public function scopeWithRefunded(Builder $query): Builder
    {
        return PaymentRefund::supported() ? $query->withSum('refunds', 'amount_minor') : $query;
    }

    /**
     * Adds the refunded total to payments that are already loaded, in one query for all of them.
     * Use it where a query could not call withRefunded() itself (a relation, a prepared collection).
     *
     * @param  \Illuminate\Database\Eloquent\Collection<int, Payment>  $payments
     */
    public static function loadRefunded($payments)
    {
        if ($payments->isNotEmpty() && PaymentRefund::supported()) {
            $payments->loadSum('refunds', 'amount_minor');
        }

        return $payments;
    }

    /**
     * What has been refunded of this payment, in minor units. Uses a loaded
     * withSum('refunds', 'amount_minor') or the refunds relation when present, so lists stay one query.
     */
    public function refundedMinor(): int
    {
        if (array_key_exists('refunds_sum_amount_minor', $this->attributes)) {
            return (int) $this->attributes['refunds_sum_amount_minor'];
        }
        if ($this->relationLoaded('refunds')) {
            return (int) $this->refunds->sum('amount_minor');
        }
        if (! $this->exists || ! PaymentRefund::supported()) {
            return 0;
        }

        return (int) $this->refunds()->sum('amount_minor');
    }

    /** What the platform still holds of this payment: its amount less recorded refunds (#44). */
    public function netMinor(): int
    {
        return max(0, $this->amountMinor() - $this->refundedMinor());
    }
}
