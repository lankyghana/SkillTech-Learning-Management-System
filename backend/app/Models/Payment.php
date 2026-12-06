<?php

namespace App\Models;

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
}
