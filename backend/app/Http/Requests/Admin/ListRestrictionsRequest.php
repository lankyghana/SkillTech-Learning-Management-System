<?php

namespace App\Http\Requests\Admin;

use App\Models\Restriction;
use App\Support\Admin\Listing;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class ListRestrictionsRequest extends FormRequest
{
    public function authorize(): bool
    {
        return (bool) $this->user()?->isAdmin();
    }

    public function rules(): array
    {
        return [
            'status' => ['sometimes', Rule::in(['active', 'released'])],
            'category' => ['sometimes', Rule::in(Restriction::REASONS)],
            'scope' => ['sometimes', Rule::in(Restriction::SCOPES)],
            'student_id' => ['sometimes', 'integer', 'min:1'],
            'enrollment_id' => ['sometimes', 'uuid'],
            'search' => ['sometimes', 'nullable', 'string', 'max:100'],
        ] + Listing::pagingRules() + Listing::sortRules(['restricted_at', 'released_at']);
    }
}
