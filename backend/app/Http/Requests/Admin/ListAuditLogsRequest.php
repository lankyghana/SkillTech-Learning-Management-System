<?php

namespace App\Http\Requests\Admin;

use App\Support\Admin\Listing;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class ListAuditLogsRequest extends FormRequest
{
    public const SORTS = ['created_at', 'id', 'event'];

    public function authorize(): bool
    {
        return (bool) $this->user()?->isAdmin();
    }

    public function rules(): array
    {
        return [
            // Exact event name, for example `notice.published`.
            'event' => ['sometimes', 'string', 'max:64'],
            // The part of the event name before the first dot, for example `notice` or `payment`.
            'category' => ['sometimes', 'string', 'max:32', 'regex:/^[a-z0-9_]+$/'],
            'actor_id' => ['sometimes', 'integer', 'min:1'],
            'subject_id' => ['sometimes', 'integer', 'min:1'],
            'target_type' => ['sometimes', 'string', 'max:64'],
            'target_id' => ['sometimes', 'string', 'max:64'],
            'source' => ['sometimes', Rule::in(['api', 'console', 'seeder'])],
            'from' => ['sometimes', 'date'],
            'to' => ['sometimes', 'date', 'after_or_equal:from'],
            // Searches the event name, both email addresses, the reason and the target id.
            'q' => ['sometimes', 'nullable', 'string', 'max:100'],
        ] + Listing::pagingRules() + Listing::sortRules(self::SORTS);
    }
}
