<?php

namespace App\Contracts;

use App\Models\RecurringRule;
use App\Models\Transaction;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

interface RecurringServiceInterface
{
    /**
     * Creates the transactions of every active rule that is due, including missed periods.
     * For Free users an occurrence over the monthly limit is skipped, not postponed.
     *
     * @return Collection<int, Transaction>
     */
    public function processDueRules(?Carbon $now = null): Collection;

    /**
     * @param array{
     *     type: string,
     *     amount: int,
     *     category_id: int,
     *     interval: string,
     *     start_date?: string,
     *     currency_code?: string,
     *     comment?: string|null,
     * } $data
     */
    public function createRule(int $userId, array $data): RecurringRule;

    /**
     * Creates a rule and at once the transactions that are already due.
     *
     * @param array{
     *     type: string,
     *     amount: int,
     *     category_id: int,
     *     interval: string,
     *     start_date: string,
     *     currency_code?: string,
     *     comment?: string|null,
     * } $data
     */
    public function startRule(User $user, array $data): RecurringRule;

    /**
     * Creates the transaction the user entered and a rule that repeats it from the next period.
     *
     * @param array{
     *     type: string,
     *     amount: int,
     *     category_id: int,
     *     interval: string,
     *     start_date: string,
     *     comment?: string|null,
     * } $data
     */
    public function startRuleFromTransaction(User $user, array $data): Transaction;

    /**
     * @param array{
     *     type?: string,
     *     amount?: int,
     *     category_id?: int,
     *     interval?: string,
     *     next_run_at?: string,
     *     currency_code?: string,
     *     comment?: string|null,
     *     is_active?: bool,
     * } $data
     */
    public function updateRule(RecurringRule $rule, array $data): RecurringRule;

    public function deactivate(RecurringRule $rule): void;

    /**
     * Periods missed while the rule was paused are not created: the rule continues from today.
     */
    public function activate(RecurringRule $rule, ?Carbon $now = null): void;
}
