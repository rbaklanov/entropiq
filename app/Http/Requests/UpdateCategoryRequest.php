<?php

namespace App\Http\Requests;

use App\Models\Category;
use App\Rules\UniqueCategoryName;
use App\Support\CategoryIcons;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateCategoryRequest extends FormRequest
{
    public function authorize(): bool
    {
        /** @var Category $category */
        $category = $this->route('category');

        return ! $category->is_system && $category->user_id === $this->user()?->id;
    }

    /** @return array<string, array<int, mixed>> */
    public function rules(): array
    {
        /** @var Category $category */
        $category = $this->route('category');
        $type = $category->type->value;

        return [
            'name' => ['required', 'string', 'max:40', new UniqueCategoryName((int) $this->user()?->id, $type, $category->id)],
            'parent_id' => ['required', 'integer', Category::systemParentRule($type)],
            'icon' => ['required', 'string', Rule::in(CategoryIcons::keys())],
        ];
    }
}
