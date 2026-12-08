<?php

namespace App\Http\Requests\Admin;

use App\Models\Cohort;
use App\Support\Admin\Listing;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class ListCohortsRequest extends FormRequest
{
    public function authorize(): bool
    {
        return (bool) $this->user()?->isAdmin();
    }

    public function rules(): array
    {
        return [
            'search' => ['sometimes', 'nullable', 'string', 'max:100'],
            // Without a status the list holds draft and active cohorts: archived ones are asked for.
            'status' => ['sometimes', Rule::in([...Cohort::STATUSES, 'all'])],
        ] + Listing::pagingRules();
    }
}
