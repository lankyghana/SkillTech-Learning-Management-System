<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\Schema;
use LogicException;

/**
 * A refund of a confirmed payment, made in the provider and recorded here (#44). Append-only.
 */
class PaymentRefund extends Model
{
    use HasUuids;

    public const UPDATED_AT = null;

    protected $fillable = [
        'payment_id',
        'amount_minor',
        'currency',
        'reason',
        'provider_reference',
        'refunded_by',
        'refunded_at',
    ];

    protected function casts(): array
    {
        return ['amount_minor' => 'integer', 'refunded_at' => 'datetime'];
    }

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('A recorded refund cannot be changed.'));
        static::deleting(fn () => throw new LogicException('A recorded refund cannot be deleted.'));
    }

    private static ?bool $supported = null;

    /**
     * Whether the table exists yet: payment code can run before this migration is applied.
     *
     * Asked once per process, not once per call. Every payment on a list asks it (through
     * Payment::refundedMinor), and each uncached answer is a query on the database's schema tables,
     * which on MySQL is slow enough to turn a page of 25 payments into seconds.
     */
    public static function supported(): bool
    {
        return self::$supported ??= Schema::hasTable('payment_refunds');
    }

    /** Forgets the answer, for a test that creates or drops the table. */
    public static function forgetSupport(): void
    {
        self::$supported = null;
    }

    public function payment(): BelongsTo
    {
        return $this->belongsTo(Payment::class);
    }

    public function refundedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'refunded_by');
    }
}
