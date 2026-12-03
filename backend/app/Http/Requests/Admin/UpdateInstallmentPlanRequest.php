<?php

namespace App\Http\Requests\Admin;

use App\Services\Admin\InstallmentPlans;
use Illuminate\Foundation\Http\FormRequest;

class UpdateInstallmentPlanRequest extends FormRequest
{
    public function authorize(): bool
    {
        return (bool) $this->user()?->isAdmin();
    }

    public function rules(): array
    {
        return [
            'name' => ['sometimes', 'string', 'min:2', 'max:120'],
            'grace_days' => ['sometimes', 'integer', 'min:0', 'max:' . InstallmentPlans::MAX_GRACE_DAYS],
            'items' => ['sometimes', 'array', 'min:' . InstallmentPlans::MIN_ITEMS, 'max:' . InstallmentPlans::MAX_ITEMS],
            'items.*.amount_minor' => ['required_with:items', 'integer', 'min:1', 'max:1000000000000'],
            'items.*.due_on' => ['required_with:items', 'date_format:Y-m-d'],
            'items.*.description' => ['sometimes', 'nullable', 'string', 'max:191'],
            'course_id' => ['prohibited'],
            'currency' => ['prohibited'],
            'total_minor' => ['prohibited'],
            'status' => ['prohibited'],
        ];
    }
}
