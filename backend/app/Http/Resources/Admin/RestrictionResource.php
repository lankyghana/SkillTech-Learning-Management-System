<?php

namespace App\Http\Resources\Admin;

use App\Models\Restriction;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin Restriction */
class RestrictionResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        /** @var Restriction $restriction */
        $restriction = $this->resource;
        $student = $restriction->relationLoaded('user') ? $restriction->user : null;
        $course = $restriction->relationLoaded('enrollment') ? $restriction->enrollment?->course : null;
        $by = $restriction->relationLoaded('restrictedBy') ? $restriction->restrictedBy : null;
        $releasedBy = $restriction->relationLoaded('releasedBy') ? $restriction->releasedBy : null;

        return [
            'id' => (string) $restriction->id,
            'status' => $restriction->isActive() ? 'active' : 'released',
            'scope' => $restriction->scope,
            // manual and policy are written by an administrator; overdue_installment by the system.
            'category' => $restriction->reason,
            'note' => $restriction->note,
            'release_condition' => $restriction->release_condition,
            'student' => $student ? ['id' => $student->id, 'name' => $student->full_name ?: $student->name, 'email' => $student->email] : null,
            'enrollment_id' => $restriction->enrollment_id ? (string) $restriction->enrollment_id : null,
            'course' => $course ? ['id' => (string) $course->id, 'title' => $course->title] : null,
            'restricted_at' => $restriction->restricted_at?->toIso8601String(),
            // Empty when the system placed it.
            'restricted_by' => $by ? ['id' => $by->id, 'name' => $by->name] : null,
            'released_at' => $restriction->released_at?->toIso8601String(),
            // `admin_override` when an administrator lifted it, `condition_met` when it lifted itself.
            'release_type' => $restriction->release_type,
            'release_note' => $restriction->release_note,
            'released_by' => $releasedBy ? ['id' => $releasedBy->id, 'name' => $releasedBy->name] : null,
            // An account-wide restriction is lifted by reactivating the account.
            'can_release' => $restriction->isActive() && $restriction->scope === Restriction::SCOPE_ENROLLMENT,
        ];
    }
}
