<?php

namespace App\Http\Resources\Admin;

use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * An account as an administrator sees it. The fields are listed here, so a column added to the
 * users table later is not published by accident.
 *
 * @mixin User
 */
class UserResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        /** @var User $user */
        $user = $this->resource;

        return [
            'id' => $user->id,
            'name' => $user->name,
            'full_name' => $user->full_name,
            'email' => $user->email,
            'role' => $user->role,
            'status' => $user->status ?: 'active',
            'phone' => $user->phone,
            'avatar_url' => $user->avatar_url,
            'has_active_enrollment' => (bool) $user->has_active_enrollment,
            'created_at' => $user->created_at?->toIso8601String(),
        ];
    }
}
