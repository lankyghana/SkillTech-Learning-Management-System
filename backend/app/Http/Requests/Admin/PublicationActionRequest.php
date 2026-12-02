<?php

namespace App\Http\Requests\Admin;

use Illuminate\Foundation\Http\FormRequest;

/** Publish, unpublish or archive a notice or announcement. The reason is optional but recorded. */
class PublicationActionRequest extends FormRequest
{
    public function authorize(): bool
    {
        return (bool) $this->user()?->isAdmin();
    }

    public function rules(): array
    {
        return ['reason' => ['sometimes', 'nullable', 'string', 'min:3', 'max:500']];
    }
}
