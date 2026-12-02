<?php

namespace App\Http\Requests\Admin;

use App\Models\InstallmentPlan;
use App\Support\Admin\Listing;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class ListInstallmentPlansRequest extends FormRequest
{
    public const SORTS = ['created_at', 'name', 'status', 'total_minor'];

    public function authorize(): bool
    {
        return (bool) $this->user()?->isAdmin();
    }

    public function rules(): array
    {
        return [
            'course_id' => ['sometimes', 'uuid'],
            'status' => ['sometimes', Rule::in([InstallmentPlan::DRAFT, InstallmentPlan::ACTIVE, InstallmentPlan::RETIRED])],
            'search' => ['sometimes', 'nullable', 'string', 'max:100'],
        ] + Listing::pagingRules() + Listing::sortRules(self::SORTS);
    }
}
