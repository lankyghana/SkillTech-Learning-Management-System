<?php

namespace App\Http\Requests\Admin;

use App\Services\Admin\InstallmentPlans;
use Illuminate\Foundation\Http\FormRequest;

class StoreInstallmentPlanRequest extends FormRequest
{
    public function authorize(): bool
    {
        return (bool) $this->user()?->isAdmin();
    }

    public function rules(): array
    {
        return [
            'course_id' => ['required', 'uuid', 'exists:courses,id'],
            'name' => ['required', 'string', 'min:2', 'max:120'],
            'grace_days' => ['sometimes', 'integer', 'min:0', 'max:' . InstallmentPlans::MAX_GRACE_DAYS],
            'items' => ['required', 'array', 'min:' . InstallmentPlans::MIN_ITEMS, 'max:' . InstallmentPlans::MAX_ITEMS],
            'items.*.amount_minor' => ['required', 'integer', 'min:1', 'max:1000000000000'],
            'items.*.due_on' => ['required', 'date_format:Y-m-d'],
            'items.*.description' => ['sometimes', 'nullable', 'string', 'max:191'],
            // Set by the server: the currency is the course's and the total is the sum of the items.
            'currency' => ['prohibited'],
            'total_minor' => ['prohibited'],
            'status' => ['prohibited'],
        ];
    }
}
