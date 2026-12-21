<?php

namespace Database\Factories;

use App\Enums\TransactionType;
use App\Models\Category;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<Category> */
class CategoryFactory extends Factory
{
    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'name' => ['ru' => fake()->word(), 'en' => fake()->word()],
            'type' => fake()->randomElement(TransactionType::cases()),
            'icon' => fake()->randomElement(['cart', 'home', 'car', 'food', 'health', 'gift']),
            'is_system' => true,
            'is_savings' => false,
            'user_id' => null,
            'sort_order' => fake()->numberBetween(0, 100),
        ];
    }

    public function ownedBy(User $user, Category $parent): static
    {
        return $this->state(fn () => [
            'is_system' => false,
            'user_id' => $user->id,
            'parent_id' => $parent->id,
            'type' => $parent->type,
            'is_savings' => $parent->is_savings,
        ]);
    }

    public function system(): static
    {
        return $this->state(fn () => [
            'is_system' => true,
            'user_id' => null,
        ]);
    }

    public function income(): static
    {
        return $this->state(fn () => [
            'type' => TransactionType::Income,
        ]);
    }

    public function savings(): static
    {
        return $this->state(fn () => [
            'type' => TransactionType::Expense,
            'is_savings' => true,
        ]);
    }

    public function expense(): static
    {
        return $this->state(fn () => [
            'type' => TransactionType::Expense,
        ]);
    }
}
