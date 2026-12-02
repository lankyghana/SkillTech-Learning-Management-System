<?php

namespace App\Http\Resources\Admin;

use App\Models\InstallmentPlan;
use App\Services\Admin\InstallmentPlans;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Carbon;

/** @mixin InstallmentPlan */
class InstallmentPlanResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        /** @var InstallmentPlan $plan */
        $plan = $this->resource;
        $course = $plan->relationLoaded('course') ? $plan->course : null;

        return [
            'id' => (string) $plan->id,
            'course' => $course ? [
                'id' => (string) $course->id,
                'title' => $course->title,
                'fee_minor' => InstallmentPlans::feeMinor($course),
            ] : ['id' => (string) $plan->course_id],
            'name' => $plan->name,
            'currency' => $plan->currency,
            'total_minor' => (int) $plan->total_minor,
            'total' => $plan->total_minor / 100,
            'installment_count' => (int) $plan->installment_count,
            'grace_days' => (int) $plan->grace_days,
            'status' => $plan->status,
            'version' => (int) $plan->version,
            // False when the course price or currency changed after the plan was written.
            'reconciles' => $course ? InstallmentPlans::reconciles($plan, $course) : null,
            // Enrolments whose current schedule was issued from this plan.
            'issued_count' => (int) ($plan->getAttribute('issued_count') ?? 0),
            'items' => $plan->relationLoaded('items')
                ? $plan->items->map(fn ($item) => [
                    'sequence' => (int) $item->sequence,
                    'amount_minor' => (int) $item->amount_minor,
                    'due_on' => $item->due_on->toDateString(),
                    'grace_ends_on' => Carbon::parse($item->due_on)->addDays((int) $plan->grace_days)->toDateString(),
                    'description' => $item->description,
                ])->values()->all()
                : [],
            'created_at' => $plan->created_at?->toIso8601String(),
            'updated_at' => $plan->updated_at?->toIso8601String(),
        ];
    }
}
