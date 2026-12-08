<?php

namespace App\Http\Requests\Admin;

use App\Support\Admin\Listing;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class ListUsersRequest extends FormRequest
{
    /** `suspended` is what deactivation sets; `pending` has not finished joining. */
    public const STATUSES = ['active', 'pending', 'suspended'];

    public const ROLES = ['student', 'instructor', 'admin'];

    public function authorize(): bool
    {
        return (bool) $this->user()?->isAdmin();
    }

    public function rules(): array
    {
        return Listing::pagingRules() + [
            'search' => ['sometimes', 'nullable', 'string', 'max:100'],
            'role' => ['sometimes', Rule::in(self::ROLES)],
            'status' => ['sometimes', Rule::in(self::STATUSES)],
        ];
    }
}
