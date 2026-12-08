<?php

namespace App\Http\Requests\Admin;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** Create (POST) or change (PUT) a cohort (#34). A change sends only the fields to change. */
class SaveCohortRequest extends FormRequest
{
    public function authorize(): bool
    {
        return (bool) $this->user()?->isAdmin();
    }

    /** Codes are stored in upper case, so "jan-web" and "JAN-WEB" are one code on every database. */
    protected function prepareForValidation(): void
    {
        if (is_string($this->input('code'))) {
            $this->merge(['code' => mb_strtoupper(trim($this->input('code')))]);
        }
    }

    public function rules(): array
    {
        $required = $this->isMethod('post') ? 'required' : 'sometimes';
        $startsOn = $this->input('starts_on');

        return [
            'code' => [$required, 'string', 'max:32', 'regex:/^[A-Z0-9]+([-_][A-Z0-9]+)*$/', Rule::unique('cohorts', 'code')->ignore($this->route('id'))],
            'name' => [$required, 'string', 'max:255'],
            'description' => ['sometimes', 'nullable', 'string', 'max:5000'],
            'starts_on' => [$required, 'date_format:Y-m-d'],
            // Against a stored start date the service compares them.
            'ends_on' => array_merge(['sometimes', 'nullable', 'date_format:Y-m-d'], $startsOn ? ['after_or_equal:starts_on'] : []),
            // States change only through activate and archive.
            'status' => ['prohibited'],
            'archived_at' => ['prohibited'],
        ];
    }

    public function messages(): array
    {
        return [
            'code.regex' => 'Use letters and numbers, separated by single hyphens or underscores.',
            'code.unique' => 'Another cohort already uses this code.',
            'ends_on.after_or_equal' => 'The end date must be on or after the start date.',
        ];
    }
}
