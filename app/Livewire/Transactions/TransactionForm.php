<?php

namespace App\Livewire\Transactions;

use App\Actions\DeleteTransaction;
use App\Contracts\RecurringServiceInterface;
use App\Contracts\SubscriptionServiceInterface;
use App\Enums\RecurringInterval;
use App\Livewire\Concerns\InteractsWithCurrentUser;
use App\Livewire\Concerns\ParsesAmountInput;
use App\Models\Category;
use App\Models\Transaction;
use Illuminate\Support\Collection;
use Illuminate\View\View;
use Livewire\Attributes\Layout;
use Livewire\Component;

#[Layout('components.layouts.app')]
class TransactionForm extends Component
{
    use InteractsWithCurrentUser;
    use ParsesAmountInput;

    public ?int $transactionId = null;

    public string $type = 'expense';

    public int $categoryId = 0;

    public string $date = '';

    public string $comment = '';

    public bool $showComment = false;

    public bool $showRecurring = false;

    public ?int $recurringRuleId = null;

    public bool $isRecurring = false;

    public string $recurringInterval = 'monthly';

    public function mount(?int $transaction = null): void
    {
        $this->date = now()->toDateString();

        if ($transaction) {
            $existing = Transaction::findOrFail($transaction);
            abort_unless($existing->user_id === $this->currentUser()->id, 403);

            $this->transactionId = $existing->id;
            $this->type = $existing->type->value;
            $this->amount = $existing->amount;
            $this->amountDisplay = $this->formatAmount($existing->amount);
            $this->categoryId = $existing->category_id;
            $this->date = $existing->date->toDateString();
            $this->comment = $existing->comment ?? '';
            $this->showComment = $this->comment !== '';
            $this->recurringRuleId = $existing->recurring_rule_id;
        }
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
            'type' => ['required'],
            'amount' => ['required', 'integer', 'min:1'],
            'categoryId' => ['required', Category::availableRule($this->currentUser()->id, $this->type)],
            'date' => ['required', 'date'],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        $typeLabel = $this->type === 'income'
            ? __('transactions.income_genitive')
            : __('transactions.expense_genitive');

        return [
            'type.required' => __('transactions.validation.type_required'),
            'amount.required' => __('transactions.validation.amount_required'),
            'amount.min' => __('transactions.validation.amount_required'),
            'categoryId.required' => __('transactions.validation.category_required', ['type' => $typeLabel]),
            'categoryId.exists' => __('transactions.validation.category_required', ['type' => $typeLabel]),
            'date.required' => __('transactions.validation.date_required'),
        ];
    }

    public function save(): void
    {
        $this->validate();

        $data = [
            'type' => $this->type,
            'amount' => $this->amount,
            'category_id' => $this->categoryId,
            'date' => $this->date,
            'comment' => $this->comment ?: null,
        ];

        if (! $this->transactionId) {
            $subscriptionService = app(SubscriptionServiceInterface::class);

            if (! $subscriptionService->canAddTransaction($this->currentUser())) {
                session()->flash('error', __('subscription.premium_required'));
                $this->redirectRoute('transactions.index');

                return;
            }
        }

        if ($this->transactionId) {
            $transaction = Transaction::findOrFail($this->transactionId);
            abort_unless($transaction->user_id === $this->currentUser()->id, 403);
            $transaction->update($data);

            session()->flash('success', __('transactions.updated'));
        } else {
            $this->createTransaction($data);

            session()->flash('success', __('transactions.created'));
        }

        $this->redirectRoute('transactions.index');
    }

    /**
     * @param array{
     *     type: string,
     *     amount: int,
     *     category_id: int,
     *     date: string,
     *     comment: ?string,
     * } $data
     */
    private function createTransaction(array $data): void
    {
        if (! $this->isRecurring) {
            Transaction::create([...$data, 'user_id' => $this->currentUser()->id]);

            return;
        }

        app(RecurringServiceInterface::class)->startRuleFromTransaction($this->currentUser(), [
            'type' => $data['type'],
            'amount' => $data['amount'],
            'category_id' => $data['category_id'],
            'interval' => $this->recurringInterval,
            'start_date' => $data['date'],
            'comment' => $data['comment'],
        ]);
    }

    public function delete(DeleteTransaction $deleteTransaction): void
    {
        if ($this->transactionId === null) {
            return;
        }

        abort_unless($deleteTransaction->execute($this->currentUser(), $this->transactionId), 404);

        session()->flash('success', __('transactions.deleted'));
        $this->redirectRoute('transactions.index');
    }

    /** @return Collection<int, Category> */
    private function getCategories(): Collection
    {
        return Category::forPicker($this->currentUser()->id, $this->type);
    }

    public function render(): View
    {
        return view('livewire.transactions.transaction-form', [
            'categories' => $this->getCategories(),
            'intervals' => RecurringInterval::cases(),
            'isEditing' => $this->transactionId !== null,
            'canCreateCategory' => app(SubscriptionServiceInterface::class)->canCreateCategory($this->currentUser()),
        ]);
    }
}
