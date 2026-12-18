<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Enrollment extends Model
{
    public const STATUS_PENDING = 'pending';

    public const STATUS_ACTIVE = 'active';

    public const STATUS_WITHDRAWN = 'withdrawn';

    public const STATUS_COMPLETED = 'completed';

    public const STATUS = [
        self::STATUS_PENDING,
        self::STATUS_ACTIVE,
        self::STATUS_WITHDRAWN,
        self::STATUS_COMPLETED,
    ];

    protected $keyType = 'string';

    public $incrementing = false;

    protected $fillable = [
        'id',
        'student_id',
        'course_id',
        'cohort_id',
        'payment_status',
        'amount_paid',
        'total_price',
        'balance_due',
        'payment_deadline',
        'access_locked',
    ];

    protected $casts = [
        'amount_paid' => 'decimal:2',
        'total_price' => 'decimal:2',
        'balance_due' => 'decimal:2',
        'payment_deadline' => 'datetime',
        'enrolled_at' => 'datetime',
        'activated_at' => 'datetime',
        'withdrawn_at' => 'datetime',
        'completed_at' => 'datetime',
        'access_locked' => 'boolean',
    ];

    public function student(): BelongsTo
    {
        return $this->belongsTo(User::class, 'student_id');
    }

    public function course(): BelongsTo
    {
        return $this->belongsTo(Course::class);
    }

    /** The intake this enrolment belongs to, if one has been assigned (#17). */
    public function cohort(): BelongsTo
    {
        return $this->belongsTo(Cohort::class);
    }

    public function installments(): HasMany
    {
        return $this->hasMany(StudentInstallment::class, 'enrollment_id');
    }

    /** Payments made for this enrolment (#18). */
    public function payments(): HasMany
    {
        return $this->hasMany(Payment::class);
    }

    /**
     * Outstanding balance in minor units (#18). With an installment schedule: the unpaid part of
     * its current installments. Without one: the course fee (total_price) less successful payments.
     */
    public function outstandingMinor(): int
    {
        $current = $this->installments()
            ->whereNull('superseded_at')
            ->whereNotIn('status', [StudentInstallment::STATUS_WAIVED, StudentInstallment::STATUS_SUPERSEDED])
            ->get();

        if ($current->isNotEmpty()) {
            return (int) $current->sum(fn (StudentInstallment $installment) => $installment->outstandingMinor());
        }

        $paid = (int) $this->payments()->withRefunded()->where('status', Payment::SUCCESSFUL)->get()
            ->sum(fn (Payment $payment) => $payment->netMinor());

        return max(0, (int) round(((string) $this->total_price) * 100) - $paid);
    }

    /** Restrictions on this enrolment, past and present (#18). */
    public function restrictions(): HasMany
    {
        return $this->hasMany(Restriction::class);
    }

    public function isWithdrawn(): bool
    {
        return $this->getAttribute('status') === self::STATUS_WITHDRAWN;
    }
}
