<?php

namespace App\Http\Requests\Admin;

use App\Models\Notice;
use App\Support\Admin\PublicationListing;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class ListNoticesRequest extends FormRequest
{
    public function authorize(): bool
    {
        return (bool) $this->user()?->isAdmin();
    }

    public function rules(): array
    {
        return PublicationListing::rules(Notice::AUDIENCES) + [
            'category' => ['sometimes', Rule::in(Notice::CATEGORIES)],
            'student_id' => ['sometimes', 'integer', 'min:1'],
        ];
    }
}
