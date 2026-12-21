<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class GoalForecastRequest extends FormRequest
{
    /** @return array<string, array<int, mixed>> */
    public function rules(): array
    {
        return [
            'additional_monthly' => ['nullable', 'integer', 'min:0', 'max:100000000'],
        ];
    }
}
