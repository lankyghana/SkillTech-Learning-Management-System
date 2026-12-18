<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A code that takes an amount or a percentage off a course's price when a student first enrols.
 * Codes are deactivated, never deleted: redemptions refer to them.
 */
class DiscountCode extends Model
{
    use HasUuids;

    public const PERCENT = 'percent';

    public const FIXED = 'fixed';

    protected $fillable = [
        'code', 'description', 'type', 'percent_bp', 'amount_minor', 'currency', 'all_courses',
        'starts_at', 'expires_at', 'max_uses', 'active', 'created_by',
    ];

    protected function casts(): array
    {
        return [
            'percent_bp' => 'integer',
            'amount_minor' => 'integer',
            'all_courses' => 'boolean',
            'active' => 'boolean',
            'max_uses' => 'integer',
            'starts_at' => 'datetime',
            'expires_at' => 'datetime',
        ];
    }

    public function courses(): BelongsToMany
    {
        return $this->belongsToMany(Course::class, 'discount_code_course');
    }

    public function redemptions(): HasMany
    {
        return $this->hasMany(DiscountRedemption::class);
    }
}
