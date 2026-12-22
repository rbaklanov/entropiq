<?php

namespace App\Services;

use App\Enums\TransactionType;
use App\Models\Transaction;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Carbon;

/**
 * @phpstan-type TransactionFilters array{
 *     type?: string,
 *     category_id?: int,
 *     from?: string,
 *     to?: string,
 *     search?: string,
 * }
 */
class TransactionService
{
    private const PER_PAGE = 20;

    /**
     * @param  TransactionFilters  $filters
     * @return LengthAwarePaginator<int, Transaction>
     */
    public function getForPeriod(int $userId, array $filters = [], int $perPage = self::PER_PAGE): LengthAwarePaginator
    {
        return $this->filtered($userId, $filters)
            ->with('category')
            ->orderByDesc('date')
            ->orderByDesc('id')
            ->paginate($perPage);
    }

    /**
     * Totals of exactly the transactions the list shows with these filters.
     *
     * @param  TransactionFilters  $filters
     * @return array{income: int, expense: int, savings: int, balance: int}
     */
    public function getFilteredSummary(int $userId, array $filters = []): array
    {
        return $this->summarize($this->filtered($userId, $filters));
    }

    /**
     * Expenses leave out transfers to savings, the balance keeps them.
     *
     * @return array{income: int, expense: int, savings: int, balance: int}
     */
    public function getSummary(int $userId, Carbon $from, Carbon $to): array
    {
        return $this->summarize(Transaction::where('user_id', $userId)->forPeriod($from, $to));
    }

    /**
     * @param  Builder<Transaction>  $query
     * @return array{income: int, expense: int, savings: int, balance: int}
     */
    private function summarize(Builder $query): array
    {
        $income = (int) (clone $query)->income()->sum('amount');
        $expense = (int) (clone $query)->consumption()->sum('amount');
        $savings = (int) (clone $query)->savingsTransfer()->sum('amount');

        return [
            'income' => $income,
            'expense' => $expense,
            'savings' => $savings,
            'balance' => $income - $expense,
        ];
    }

    /**
     * @return array<int, array{category_id: int, total: int, count: int}>
     */
    public function getByCategory(int $userId, Carbon $from, Carbon $to, TransactionType $type): array
    {
        return Transaction::where('user_id', $userId)
            ->forPeriod($from, $to)
            ->when(
                $type === TransactionType::Expense,
                fn (Builder $query) => $query->consumption(),
                fn (Builder $query) => $query->where('type', $type),
            )
            ->selectRaw('category_id, SUM(amount) as total, COUNT(*) as count')
            ->groupBy('category_id')
            ->orderByDesc('total')
            ->get()
            ->map(fn (Transaction $row) => [
                'category_id' => (int) $row->category_id,
                'total' => (int) $row->getAttribute('total'),
                'count' => (int) $row->getAttribute('count'),
            ])
            ->all();
    }

    /**
     * @param  TransactionFilters  $filters
     * @return Builder<Transaction>
     */
    private function filtered(int $userId, array $filters): Builder
    {
        return Transaction::where('user_id', $userId)
            ->when($filters['type'] ?? null, fn (Builder $q, string $type) => $q->where('type', $type))
            ->when($filters['category_id'] ?? null, fn (Builder $q, int $id) => $q->byCategory($id))
            ->when(
                isset($filters['from'], $filters['to']) && $filters['from'] !== '' && $filters['to'] !== '',
                fn (Builder $q) => $q->forPeriod(
                    Carbon::parse($filters['from'] ?? ''),
                    Carbon::parse($filters['to'] ?? ''),
                ),
            )
            ->when(
                $filters['search'] ?? null,
                fn (Builder $q, string $search) => $q->where('comment', 'ilike', "%{$search}%"),
            );
    }
}
