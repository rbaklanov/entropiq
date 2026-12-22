<?php

namespace App\Livewire\Settings;

use App\Contracts\SubscriptionServiceInterface;
use App\Livewire\Concerns\InteractsWithCurrentUser;
use App\Models\Category;
use App\Services\SubscriptionService;
use Illuminate\Support\Collection;
use Illuminate\View\View;
use Livewire\Attributes\Layout;
use Livewire\Component;

#[Layout('components.layouts.app')]
class CategoriesList extends Component
{
    use InteractsWithCurrentUser;

    public function render(SubscriptionServiceInterface $subscriptions): View
    {
        $user = $this->currentUser();

        /** @var Collection<int, Category> $categories */
        $categories = Category::ownedBy($user->id)
            ->with('parent')
            ->withCount('transactions')
            ->get()
            ->sortBy(fn (Category $category) => [
                $category->type->value === 'expense' ? 0 : 1,
                $category->parent->sort_order ?? 0,
                mb_strtolower($category->localizedName()),
            ])
            ->values();

        return view('livewire.settings.categories-list', [
            'categories' => $categories,
            'limit' => $subscriptions->ownCategoryLimit($user),
            'canCreate' => $subscriptions->canCreateCategory($user),
            'isPremium' => $subscriptions->isPremium($user),
            'freeLimit' => SubscriptionService::FREE_OWN_CATEGORY_LIMIT,
            'premiumLimit' => SubscriptionService::PREMIUM_OWN_CATEGORY_LIMIT,
        ]);
    }
}
