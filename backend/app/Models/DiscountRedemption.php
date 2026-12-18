<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One use of a discount code, with the amounts it was given at. Never edited once redeemed. */
class DiscountRedemption extends Model
{
    use HasUuids;

    public const RESERVED = 'reserved';

    public const REDEEMED = 'redeemed';

    public const RELEASED = 'released';

    protected $fillable = [
        'discount_code_id', 'code', 'student_id', 'course_id', 'payment_id', 'enrollment_id', 'status',
        'original_total_minor', 'discount_minor', 'final_total_minor', 'currency',
        'reserved_until', 'redeemed_at', 'released_at',
    ];

    protected function casts(): array
    {
        return [
            'original_total_minor' => 'integer',
            'discount_minor' => 'integer',
            'final_total_minor' => 'integer',
            'reserved_until' => 'datetime',
            'redeemed_at' => 'datetime',
            'released_at' => 'datetime',
        ];
    }

    public function discountCode(): BelongsTo
    {
        return $this->belongsTo(DiscountCode::class);
    }

    public function student(): BelongsTo
    {
        return $this->belongsTo(User::class, 'student_id');
    }

    public function course(): BelongsTo
    {
        return $this->belongsTo(Course::class);
    }
}
