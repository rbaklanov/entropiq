<?php

namespace App\Http\Requests;

use App\Enums\RecurringInterval;
use App\Enums\TransactionType;
use App\Models\Category;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreRecurringRuleRequest extends FormRequest
{
    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'type' => ['required', Rule::enum(TransactionType::class)],
            'amount' => ['required', 'integer', 'min:1'],
            'category_id' => ['required', Category::availableRule($this->user()?->id, $this->string('type')->toString())],
            'interval' => ['required', Rule::enum(RecurringInterval::class)],
            'start_date' => ['required', 'date'],
            'currency_code' => ['sometimes', 'string', 'size:3'],
            'comment' => ['nullable', 'string', 'max:255'],
        ];
    }

    /**
     * @return array{
     *     type: string,
     *     amount: int,
     *     category_id: int,
     *     interval: string,
     *     start_date: string,
     *     currency_code?: string,
     *     comment: ?string,
     * }
     */
    public function ruleData(): array
    {
        $data = [
            'type' => $this->string('type')->toString(),
            'amount' => $this->integer('amount'),
            'category_id' => $this->integer('category_id'),
            'interval' => $this->string('interval')->toString(),
            'start_date' => $this->string('start_date')->toString(),
            'comment' => $this->filled('comment') ? $this->string('comment')->toString() : null,
        ];

        if ($this->has('currency_code')) {
            $data['currency_code'] = $this->string('currency_code')->toString();
        }

        return $data;
    }
}
