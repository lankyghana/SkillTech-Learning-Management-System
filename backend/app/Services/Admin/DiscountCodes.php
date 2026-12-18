<?php

namespace App\Services\Admin;

use App\Models\DiscountCode;
use App\Models\DiscountRedemption;
use App\Models\User;
use App\Support\AuditTrail;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Administrators' changes to discount codes. Codes are never deleted: they are switched off, so
 * every redemption keeps the code it was made with. Once a code has been used (or is held by a
 * payment in progress) what it takes off cannot change.
 */
class DiscountCodes
{
    /** No 0, O, 1 or I, so a code read out or typed by hand is not mistaken. */
    private const ALPHABET = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';

    private const VALUE_FIELDS = ['type', 'percent_bp', 'amount_minor', 'currency'];

    public function suggest(?string $prefix = null): string
    {
        $prefix = $prefix !== null && $prefix !== '' ? strtoupper($prefix) . '-' : '';
        $length = $prefix === '' ? 10 : 8;

        for ($attempt = 0; $attempt < 20; $attempt++) {
            $random = '';
            for ($i = 0; $i < $length; $i++) {
                $random .= self::ALPHABET[random_int(0, strlen(self::ALPHABET) - 1)];
            }
            if (! DiscountCode::query()->where('code', $prefix . $random)->exists()) {
                return $prefix . $random;
            }
        }

        throw ValidationException::withMessages(['code' => ['A free code could not be generated. Try again.']]);
    }

    /** @param array<string, mixed> $data validated, with the value already in minor units */
    public function create(User $actor, array $data): DiscountCode
    {
        return DB::transaction(function () use ($actor, $data) {
            $code = $data['code'] ?? null;
            if ($code === null || $code === '') {
                $code = $this->suggest($data['prefix'] ?? null);
            }
            $code = strtoupper($code);
            if (DiscountCode::query()->where('code', $code)->exists()) {
                throw ValidationException::withMessages(['code' => ['That code already exists.']]);
            }

            $courseIds = $data['course_ids'] ?? [];
            $discount = DiscountCode::query()->create([
                'code' => $code,
                'description' => $data['description'] ?? null,
                'type' => $data['type'],
                'percent_bp' => $data['type'] === DiscountCode::PERCENT ? $data['percent_bp'] : null,
                'amount_minor' => $data['type'] === DiscountCode::FIXED ? $data['amount_minor'] : null,
                'currency' => $data['type'] === DiscountCode::FIXED ? strtoupper($data['currency']) : null,
                'all_courses' => (bool) ($data['all_courses'] ?? true),
                'starts_at' => $data['starts_at'] ?? null,
                'expires_at' => $data['expires_at'] ?? null,
                'max_uses' => $data['max_uses'] ?? null,
                'active' => (bool) ($data['active'] ?? true),
                'created_by' => $actor->id,
            ]);
            if (! $discount->all_courses) {
                $discount->courses()->sync($courseIds);
            }

            AuditTrail::log('discount_code.created', $actor, 'discount_code', $discount->id, after: $this->snapshot($discount));

            return $discount;
        });
    }

    /** @param array<string, mixed> $data */
    public function update(User $actor, string $id, array $data): DiscountCode
    {
        return DB::transaction(function () use ($actor, $id, $data) {
            /** @var DiscountCode $discount */
            $discount = DiscountCode::query()->whereKey($id)->lockForUpdate()->firstOrFail();
            $before = $this->snapshot($discount);

            $changesValue = false;
            foreach (self::VALUE_FIELDS as $field) {
                if (array_key_exists($field, $data) && $data[$field] != $discount->{$field}) {
                    $changesValue = true;
                }
            }
            if ($changesValue && $this->hasBeenUsed($discount)) {
                throw ValidationException::withMessages(['type' => ['This code has been used, so what it takes off cannot change. Deactivate it and create a new one.']]);
            }

            if (array_key_exists('max_uses', $data) && $data['max_uses'] !== null && $data['max_uses'] < $this->usesCount($discount)) {
                throw ValidationException::withMessages(['max_uses' => ['The limit cannot be below the ' . $this->usesCount($discount) . ' uses already counted.']]);
            }

            $discount->fill(array_intersect_key($data, array_flip([
                'description', 'type', 'percent_bp', 'amount_minor', 'currency', 'all_courses', 'starts_at', 'expires_at', 'max_uses', 'active',
            ])));
            if ($discount->type === DiscountCode::PERCENT) {
                $discount->amount_minor = null;
                $discount->currency = null;
            } else {
                $discount->percent_bp = null;
                $discount->currency = strtoupper((string) $discount->currency);
            }
            $discount->save();

            if (array_key_exists('course_ids', $data) || array_key_exists('all_courses', $data)) {
                $discount->courses()->sync($discount->all_courses ? [] : ($data['course_ids'] ?? $discount->courses()->pluck('courses.id')->all()));
            }

            AuditTrail::log('discount_code.updated', $actor, 'discount_code', $discount->id, $before, $this->snapshot($discount->refresh()));

            return $discount;
        });
    }

    public function setActive(User $actor, string $id, bool $active): DiscountCode
    {
        return DB::transaction(function () use ($actor, $id, $active) {
            /** @var DiscountCode $discount */
            $discount = DiscountCode::query()->whereKey($id)->lockForUpdate()->firstOrFail();
            if ($discount->active !== $active) {
                $discount->active = $active;
                $discount->save();
                AuditTrail::log($active ? 'discount_code.activated' : 'discount_code.deactivated', $actor, 'discount_code', $discount->id, ['active' => ! $active], ['active' => $active]);
            }

            return $discount;
        });
    }

    /** Uses counted against the limit: redeemed, and reserved by a payment still in time. */
    public function usesCount(DiscountCode $code): int
    {
        return $code->redemptions()->where(fn ($q) => $q->where('status', DiscountRedemption::REDEEMED)
            ->orWhere(fn ($q) => $q->where('status', DiscountRedemption::RESERVED)->where('reserved_until', '>', now())))->count();
    }

    private function hasBeenUsed(DiscountCode $code): bool
    {
        return $this->usesCount($code) > 0;
    }

    /** @return array<string, mixed> */
    private function snapshot(DiscountCode $code): array
    {
        return $code->only(['code', 'type', 'percent_bp', 'amount_minor', 'currency', 'all_courses', 'max_uses', 'active'])
            + ['starts_at' => $code->starts_at?->toAtomString(), 'expires_at' => $code->expires_at?->toAtomString()]
            + ['course_ids' => $code->all_courses ? [] : $code->courses()->pluck('courses.id')->sort()->values()->all()];
    }
}
