<?php

namespace App\Contracts;

use App\Models\Category;
use App\Models\User;

interface CategoryServiceInterface
{
    /** @param array{name: string, parent_id: int, icon: string} $data */
    public function create(User $user, array $data): Category;

    /** @param array{name: string, parent_id: int, icon: string} $data */
    public function update(Category $category, array $data): Category;

    /**
     * Moves the category's transactions and recurring rules into the system
     * category it sits in, then deletes it.
     */
    public function delete(Category $category): void;
}
