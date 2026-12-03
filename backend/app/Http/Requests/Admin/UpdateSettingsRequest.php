<?php

namespace App\Http\Requests\Admin;

use App\Support\Admin\SettingsRegistry;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

class UpdateSettingsRequest extends FormRequest
{
    public function authorize(): bool
    {
        return (bool) $this->user()?->isAdmin();
    }

    public function rules(): array
    {
        return SettingsRegistry::rules();
    }

    /**
     * An allow-list: a key that is not a listed setting cannot be written, whatever it is called.
     * Credentials, the platform currency and the enrolment fee have their own endpoints.
     */
    public function after(): array
    {
        return [function (Validator $validator) {
            $allowed = array_keys(SettingsRegistry::editable());
            $unknown = array_diff(array_keys($this->all()), $allowed);

            foreach ($unknown as $key) {
                $validator->errors()->add((string) $key, 'This setting cannot be changed here.');
            }

            if ($unknown === [] && array_intersect($allowed, array_keys($this->all())) === []) {
                $validator->errors()->add('settings', 'Send at least one setting to change.');
            }
        }];
    }
}
