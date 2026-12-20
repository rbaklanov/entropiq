<?php

namespace App\Livewire\Transactions;

use App\Contracts\RecurringServiceInterface;
use App\Enums\RecurringInterval;
use App\Enums\TransactionType;
use App\Livewire\Concerns\ParsesAmountInput;
use App\Models\Category;
use App\Models\RecurringRule;
use Illuminate\Support\Collection;
use Illuminate\Validation\Rule;
use Illuminate\View\View;
use Livewire\Attributes\Layout;
use Livewire\Component;

#[Layout('components.layouts.app')]
class RecurringRuleForm extends Component
{
    use ParsesAmountInput;

    public ?int $ruleId = null;

    public string $type = 'expense';

    public int $categoryId = 0;

    public string $interval = 'monthly';

    public string $date = '';

    public string $comment = '';

    public bool $isActive = true;

    public function mount(?RecurringRule $rule = null): void
    {
        $this->date = now()->toDateString();

        if (! $rule?->exists) {
            return;
        }

        abort_unless($rule->user_id === auth()->id(), 403);

        $this->ruleId = $rule->id;
        $this->type = $rule->type->value;
        $this->amount = $rule->amount;
        $this->amountDisplay = $this->formatAmount($rule->amount);
        $this->categoryId = $rule->category_id;
        $this->interval = $rule->interval->value;
        $this->date = $rule->next_run_at->toDateString();
        $this->comment = $rule->comment ?? '';
        $this->isActive = $rule->is_active;
    }

    public function setType(string $type): void
    {
        $this->type = $type;
        $this->categoryId = 0;
    }

    public function selectCategory(int $id): void
    {
        $this->categoryId = $id;
    }

    /** @return array<string, array<int, mixed>> */
    public function rules(): array
    {
        return [
            'type' => ['required', Rule::enum(TransactionType::class)],
            'amount' => ['required', 'integer', 'min:1'],
            'categoryId' => [
                'required',
                Rule::exists('categories', 'id')
                    ->where('type', $this->type)
                    ->where(fn ($query) => $query->where('is_system', true)->orWhere('user_id', auth()->id())),
            ],
            'interval' => ['required', Rule::enum(RecurringInterval::class)],
            'date' => ['required', 'date'],
            'comment' => ['nullable', 'string', 'max:255'],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        $typeLabel = $this->type === 'income'
            ? __('transactions.income_genitive')
            : __('transactions.expense_genitive');

        return [
            'amount.required' => __('transactions.validation.amount_required'),
            'amount.min' => __('transactions.validation.amount_required'),
            'categoryId.required' => __('transactions.validation.category_required', ['type' => $typeLabel]),
            'categoryId.exists' => __('transactions.validation.category_required', ['type' => $typeLabel]),
            'date.required' => __('transactions.validation.date_required'),
        ];
    }

    public function save(RecurringServiceInterface $recurring): void
    {
        $this->validate();

        $data = [
            'type' => $this->type,
            'amount' => $this->amount,
            'category_id' => $this->categoryId,
            'interval' => $this->interval,
            'comment' => $this->comment ?: null,
        ];

        if ($this->ruleId) {
            $recurring->updateRule($this->ownRule(), [...$data, 'next_run_at' => $this->date]);
            session()->flash('success', __('recurring.updated'));
            $this->redirectRoute('recurring.index');

            return;
        }

        $recurring->startRule(auth()->user(), [...$data, 'start_date' => $this->date]);
        session()->flash('success', __('recurring.created'));
        $this->redirectRoute('recurring.index');
    }

    public function delete(): void
    {
        $this->ownRule()->delete();

        session()->flash('success', __('recurring.deleted'));
        $this->redirectRoute('recurring.index');
    }

    private function ownRule(): RecurringRule
    {
        return RecurringRule::where('user_id', auth()->id())->findOrFail($this->ruleId);
    }

    /** @return Collection<int, Category> */
    private function getCategories(): Collection
    {
        return Category::forUser(auth()->id())
            ->where('type', $this->type)
            ->orderBy('sort_order')
            ->get();
    }

    public function render(): View
    {
        return view('livewire.transactions.recurring-rule-form', [
            'categories' => $this->getCategories(),
            'intervals' => RecurringInterval::cases(),
            'isEditing' => $this->ruleId !== null,
        ]);
    }
}
