<?php

namespace App\Livewire\Settings;

use App\Contracts\CategoryServiceInterface;
use App\Contracts\SubscriptionServiceInterface;
use App\Enums\TransactionType;
use App\Livewire\Concerns\InteractsWithCurrentUser;
use App\Models\Category;
use App\Rules\UniqueCategoryName;
use App\Support\CategoryIcons;
use Illuminate\Support\Collection;
use Illuminate\Validation\Rule;
use Illuminate\View\View;
use Livewire\Attributes\Layout;
use Livewire\Component;

#[Layout('components.layouts.app')]
class CategoryForm extends Component
{
    use InteractsWithCurrentUser;

    public ?int $categoryId = null;

    public string $type = 'expense';

    public string $name = '';

    public int $parentId = 0;

    public string $icon = '';

    public bool $iconChosen = false;

    public function mount(?Category $category = null): void
    {
        if ($category?->exists) {
            abort_unless($category->user_id === $this->currentUser()->id && ! $category->is_system, 404);

            $this->categoryId = $category->id;
            $this->type = $category->type->value;
            $this->name = $category->localizedName();
            $this->parentId = (int) $category->parent_id;
            $this->icon = $category->icon;
            $this->iconChosen = true;

            return;
        }

        if (! app(SubscriptionServiceInterface::class)->canCreateCategory($this->currentUser())) {
            session()->flash('error', __('categories.limit_reached'));
            $this->redirectRoute('settings.categories.index');
        }
    }

    public function setType(string $type): void
    {
        if ($this->categoryId !== null) {
            return;
        }

        $this->type = $type;
        $this->parentId = 0;

        if (! $this->iconChosen) {
            $this->icon = '';
        }
    }

    public function selectCategory(int $id): void
    {
        $this->parentId = $id;

        if ($this->iconChosen) {
            return;
        }

        $parentIcon = CategoryIcons::normalize(Category::system()->find($id)?->icon);

        $this->icon = in_array($parentIcon, CategoryIcons::keys(), true) ? $parentIcon : '';
    }

    public function selectIcon(string $icon): void
    {
        $this->icon = $icon;
        $this->iconChosen = true;
    }

    /** @return array<string, array<int, mixed>> */
    public function rules(): array
    {
        return [
            'type' => ['required', Rule::enum(TransactionType::class)],
            'name' => ['required', 'string', 'max:40', new UniqueCategoryName((int) $this->currentUser()->id, $this->type, $this->categoryId)],
            'parentId' => ['required', Category::systemParentRule($this->type)],
            'icon' => ['required', Rule::in(CategoryIcons::keys())],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'name.required' => __('categories.validation.name_required'),
            'parentId.required' => __('categories.validation.parent_required'),
            'parentId.exists' => __('categories.validation.parent_required'),
            'icon.required' => __('categories.validation.icon_required'),
            'icon.in' => __('categories.validation.icon_required'),
        ];
    }

    public function save(CategoryServiceInterface $categories, SubscriptionServiceInterface $subscriptions): void
    {
        $this->name = trim($this->name);
        $this->validate();

        $data = ['name' => $this->name, 'parent_id' => $this->parentId, 'icon' => $this->icon];

        if ($this->categoryId !== null) {
            $categories->update($this->ownCategory(), $data);
            session()->flash('success', __('categories.updated'));
            $this->redirectRoute('settings.categories.index');

            return;
        }

        if (! $subscriptions->canCreateCategory($this->currentUser())) {
            session()->flash('error', __('categories.limit_reached'));
            $this->redirectRoute('settings.categories.index');

            return;
        }

        $categories->create($this->currentUser(), $data);
        session()->flash('success', __('categories.created'));
        $this->redirectRoute('settings.categories.index');
    }

    public function delete(CategoryServiceInterface $categories): void
    {
        $category = $this->ownCategory();
        $parentName = $category->parent?->localizedName() ?? '';

        $categories->delete($category);

        session()->flash('success', __('categories.deleted', ['parent' => $parentName]));
        $this->redirectRoute('settings.categories.index');
    }

    private function ownCategory(): Category
    {
        return Category::ownedBy((int) $this->currentUser()->id)->findOrFail($this->categoryId);
    }

    /** @return Collection<int, Category> */
    private function parents(): Collection
    {
        return Category::system()
            ->where('type', $this->type)
            ->orderBy('sort_order')
            ->get()
            ->toBase();
    }

    public function render(): View
    {
        $savedParentName = $this->categoryId !== null
            ? $this->ownCategory()->parent?->localizedName()
            : null;

        return view('livewire.settings.category-form', [
            'parents' => $this->parents(),
            'icons' => CategoryIcons::keys(),
            'isEditing' => $this->categoryId !== null,
            'savedParentName' => $savedParentName,
        ]);
    }
}
