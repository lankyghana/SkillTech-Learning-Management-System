<?php

namespace App\Models;

use App\Support\Audit\AppendOnlyBuilder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

/**
 * An administrator's note on a payment. Append-only, and never a change to the payment itself.
 * Row-by-row updates and deletes are refused by model events, mass ones by the query builder.
 */
class PaymentReview extends Model
{
    use HasUuids;

    public const UPDATED_AT = null;

    public const REVIEWED = 'reviewed';

    public const FLAGGED = 'flagged';

    protected $fillable = ['payment_id', 'reviewer_id', 'decision', 'note'];

    protected function casts(): array
    {
        return ['created_at' => 'datetime'];
    }

    public function reviewer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reviewer_id');
    }

    public function newEloquentBuilder($query): AppendOnlyBuilder
    {
        return new AppendOnlyBuilder($query);
    }

    protected static function booted(): void
    {
        $refuse = function (): void {
            throw new LogicException('Payment reviews cannot be changed or deleted.');
        };

        static::updating($refuse);
        static::deleting($refuse);
    }
}
