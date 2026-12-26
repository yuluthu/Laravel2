<?php

namespace App\Http\Requests\Settings;

use App\Concerns\PasswordValidationRules;
use App\Concerns\ProfileValidationRules;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

class ProfileUpdateRequest extends FormRequest
{
    use PasswordValidationRules, ProfileValidationRules;

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            ...$this->profileRules($this->user()->id),
            // Whoever holds the email can reset the password, so a borrowed device mustn't be enough to change it.
            ...($this->input('email') === $this->user()->email ? [] : ['current_password' => $this->currentPasswordRules()]),
            // Referee tests the user says they've passed; the profile form always sends the full set.
            'tests' => ['nullable', 'array'],
            'tests.*' => ['integer', 'distinct', 'exists:referee_tests,id'],
        ];
    }
}
