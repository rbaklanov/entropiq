<?php

namespace App\Rules;

use App\Models\Category;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/**
 * An own category may not repeat, ignoring case, the name of a system category
 * or of the user's own category of the same type.
 */
class UniqueCategoryName implements ValidationRule
{
    public function __construct(
        private readonly int $userId,
        private readonly string $type,
        private readonly ?int $ignoreId = null,
    ) {}

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        $name = mb_strtolower(trim((string) $value));

        $taken = Category::forUser($this->userId)
            ->where('type', $this->type)
            ->when($this->ignoreId !== null, fn ($query) => $query->whereKeyNot($this->ignoreId))
            ->get()
            ->contains(fn (Category $category) => collect($category->name)
                ->contains(fn (string $existing) => mb_strtolower($existing) === $name));

        if ($taken) {
            $fail(__('categories.validation.name_taken'));
        }
    }
}
