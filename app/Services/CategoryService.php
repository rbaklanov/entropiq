<?php

namespace App\Services;

use App\Contracts\CategoryServiceInterface;
use App\Models\Category;
use App\Models\RecurringRule;
use App\Models\Transaction;
use App\Models\User;
use Illuminate\Support\Facades\DB;

class CategoryService implements CategoryServiceInterface
{
    public function create(User $user, array $data): Category
    {
        $parent = $this->systemCategory($data['parent_id']);

        return Category::create([
            'name' => $this->localizedName($data['name']),
            'type' => $parent->type,
            'icon' => $data['icon'],
            'is_system' => false,
            'is_savings' => $parent->is_savings,
            'user_id' => $user->id,
            'parent_id' => $parent->id,
            'sort_order' => 0,
        ]);
    }

    public function update(Category $category, array $data): Category
    {
        $parent = $this->systemCategory($data['parent_id']);

        $category->update([
            'name' => $this->localizedName($data['name']),
            'icon' => $data['icon'],
            'is_savings' => $parent->is_savings,
            'parent_id' => $parent->id,
        ]);

        return $category;
    }

    public function delete(Category $category): void
    {
        DB::transaction(function () use ($category) {
            Transaction::where('category_id', $category->id)->update(['category_id' => $category->parent_id]);
            RecurringRule::where('category_id', $category->id)->update(['category_id' => $category->parent_id]);

            $category->delete();
        });
    }

    private function systemCategory(int $id): Category
    {
        return Category::system()->findOrFail($id);
    }

    /**
     * An own category has one name the user typed, shown in every locale.
     *
     * @return array<string, string>
     */
    private function localizedName(string $name): array
    {
        $name = trim($name);

        return ['ru' => $name, 'en' => $name];
    }
}
