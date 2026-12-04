<?php

namespace App\Http\Requests\Events;

use Illuminate\Foundation\Http\FormRequest;

class BaseEventRequest extends FormRequest
{
    public const REQUEST_TYPE = null;

    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'requestType' => 'required|in:'.static::REQUEST_TYPE,
            'data' => 'required',
            'data.name' => [
                'required',
                'between:5,255',
                'unique:events,name',
            ],
        ];
    }

    public function messages()
    {
        return [
            'data.name' => 'Another event with that name already exists',
            'data.name.between' => 'Event name must be between :min and :max characters',
        ];
    }
}
