<?php

namespace App\Http\Requests\Admin;

use Illuminate\Foundation\Http\FormRequest;

class IssueInstallmentScheduleRequest extends FormRequest
{
    public function authorize(): bool
    {
        return (bool) $this->user()?->isAdmin();
    }

    public function rules(): array
    {
        return [
            'plan_id' => ['required', 'uuid', 'exists:installment_plans,id'],
            'reason' => ['required', 'string', 'min:3', 'max:500'],
        ];
    }
}
