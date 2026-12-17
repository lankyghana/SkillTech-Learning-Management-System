<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

/**
 * The part of a payment that paid one installment (#18). Append-only: a correction is a new
 * row with a negative amount and reverses_id set, never an edit or a delete.
 */
class PaymentAllocation extends Model
{
    use HasUuids;

    public const UPDATED_AT = null;

    public const SOURCE_PAYMENT = 'payment';

    public const SOURCE_ADMIN = 'admin';

    public const SOURCE_BACKFILL = 'backfill';

    /** A negative row written because a refund was recorded or the schedule was replaced (#44). */
    public const SOURCE_CORRECTION = 'correction';

    public const SOURCES = [self::SOURCE_PAYMENT, self::SOURCE_ADMIN, self::SOURCE_BACKFILL, self::SOURCE_CORRECTION];

    protected $fillable = [
        'payment_id',
        'student_installment_id',
        'amount_minor',
        'currency',
        'source',
        'reverses_id',
        'allocated_by',
    ];

    protected function casts(): array
    {
        return ['amount_minor' => 'integer'];
    }

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('Payment allocations cannot be changed. Add a reversing allocation instead.'));
        static::deleting(fn () => throw new LogicException('Payment allocations cannot be deleted. Add a reversing allocation instead.'));
    }

    public function payment(): BelongsTo
    {
        return $this->belongsTo(Payment::class);
    }

    public function installment(): BelongsTo
    {
        return $this->belongsTo(StudentInstallment::class, 'student_installment_id');
    }

    public function reverses(): BelongsTo
    {
        return $this->belongsTo(self::class, 'reverses_id');
    }

    public function allocatedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'allocated_by');
    }
}
