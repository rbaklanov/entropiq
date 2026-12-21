<?php

namespace App\Http\Requests;

use App\Enums\TransactionType;
use App\Models\Category;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreTransactionRequest extends FormRequest
{
    /** @return array<string, array<int, mixed>> */
    public function rules(): array
    {
        return [
            'type' => ['required', Rule::enum(TransactionType::class)],
            'amount' => ['required', 'integer', 'min:1'],
            'category_id' => ['required', Category::availableRule($this->user()?->id, $this->string('type')->toString())],
            'date' => ['required', 'date'],
            'comment' => ['nullable', 'string', 'max:255'],
        ];
    }
}
