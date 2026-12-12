<?php

namespace App\Http\Requests\Auth;

use Illuminate\Foundation\Http\FormRequest;

class PinSwitchRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, list<string>> */
    public function rules(): array
    {
        return [
            'staff_code' => ['required', 'string', 'max:20'],
            'pin' => ['required', 'string', 'regex:/^\d{4,6}$/'],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return ['pin.regex' => 'The PIN must be 4 to 6 digits.'];
    }
}
