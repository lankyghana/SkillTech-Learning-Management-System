<?php

namespace App\Http\Resources\Admin;

use App\Models\Cohort;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin Cohort */
class CohortResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        /** @var Cohort $cohort */
        $cohort = $this->resource;

        return [
            'id' => (string) $cohort->id,
            'code' => $cohort->code,
            'name' => $cohort->name,
            'description' => $cohort->description,
            'starts_on' => $cohort->starts_on?->toDateString(),
            'ends_on' => $cohort->ends_on?->toDateString(),
            'status' => $cohort->status,
            'archived_at' => $cohort->archived_at?->toIso8601String(),
            'courses_count' => (int) $cohort->getAttribute('courses_count'),
            'enrollments_count' => (int) $cohort->getAttribute('enrollments_count'),
        ];
    }
}
