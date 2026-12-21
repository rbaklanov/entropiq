<?php

namespace App\Http\Requests;

use App\Enums\TransactionType;
use App\Models\Category;
use App\Rules\UniqueCategoryName;
use App\Support\CategoryIcons;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreCategoryRequest extends FormRequest
{
    /** @return array<string, array<int, mixed>> */
    public function rules(): array
    {
        $type = $this->string('type')->toString();

        return [
            'type' => ['required', Rule::enum(TransactionType::class)],
            'name' => ['required', 'string', 'max:40', new UniqueCategoryName((int) $this->user()?->id, $type)],
            'parent_id' => ['required', 'integer', Category::systemParentRule($type)],
            'icon' => ['required', 'string', Rule::in(CategoryIcons::keys())],
        ];
    }
}
