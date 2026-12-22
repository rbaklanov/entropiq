<?php

namespace App\Services;

use App\Contracts\RecurringServiceInterface;
use App\Contracts\SubscriptionServiceInterface;
use App\Models\RecurringRule;
use App\Models\Transaction;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class RecurringService implements RecurringServiceInterface
{
    public function __construct(
        private readonly SubscriptionServiceInterface $subscriptions,
    ) {}

    public function processDueRules(?Carbon $now = null): Collection
    {
        $now ??= now();

        $rules = RecurringRule::due($now)
            ->whereHas('user')
            ->with('user')
            ->get();

        return $rules->flatMap(fn (RecurringRule $rule) => $this->runRule($rule, $now))->values();
    }

    public function createRule(int $userId, array $data): RecurringRule
    {
        $nextRunAt = Carbon::parse($data['start_date'] ?? now()->toDateString())->startOfDay();

        return RecurringRule::create([
            'user_id' => $userId,
            'type' => $data['type'],
            'amount' => $data['amount'],
            'category_id' => $data['category_id'],
            'currency_code' => $data['currency_code'] ?? 'RUB',
            'comment' => $data['comment'] ?? null,
            'interval' => $data['interval'],
            'anchor_day' => $nextRunAt->day,
            'next_run_at' => $nextRunAt,
            'is_active' => true,
        ]);
    }

    public function startRule(User $user, array $data): RecurringRule
    {
        return DB::transaction(function () use ($user, $data) {
            $rule = $this->createRule($user->id, $data);
            $rule->setRelation('user', $user);

            $this->runRule($rule, now());

            return $rule;
        });
    }

    public function startRuleFromTransaction(User $user, array $data): Transaction
    {
        return DB::transaction(function () use ($user, $data) {
            $rule = $this->createRule($user->id, $data);
            $rule->setRelation('user', $user);

            $transaction = $this->createTransactionFromRule($rule);
            $rule->next_run_at = $rule->calculateNextRunAt();
            $rule->save();

            $this->runRule($rule, now());

            return $transaction;
        });
    }

    public function updateRule(RecurringRule $rule, array $data): RecurringRule
    {
        $rule->fill($data);

        if (array_key_exists('next_run_at', $data)) {
            $rule->next_run_at = Carbon::parse($data['next_run_at'])->startOfDay();
            $rule->anchor_day = $rule->next_run_at->day;
        }

        $rule->save();

        return $rule;
    }

    public function deactivate(RecurringRule $rule): void
    {
        $rule->update(['is_active' => false]);
    }

    public function activate(RecurringRule $rule, ?Carbon $now = null): void
    {
        $today = ($now ?? now())->copy()->startOfDay();

        while ($rule->next_run_at < $today) {
            $rule->next_run_at = $rule->calculateNextRunAt();
        }

        $rule->is_active = true;
        $rule->save();
    }

    /** @return Collection<int, Transaction> */
    private function runRule(RecurringRule $rule, Carbon $now): Collection
    {
        $created = collect();
        $skipped = 0;

        $user = $rule->user;

        if ($user === null) {
            return $created;
        }

        while ($rule->next_run_at <= $now) {
            if ($this->subscriptions->canAddTransaction($user, $rule->next_run_at)) {
                $created->push($this->createTransactionFromRule($rule));
            } else {
                $skipped++;
            }

            $rule->next_run_at = $rule->calculateNextRunAt();
        }

        $rule->save();

        if ($skipped > 0) {
            Log::info('Recurring rule occurrences skipped over the Free limit', [
                'rule_id' => $rule->id,
                'skipped' => $skipped,
            ]);
        }

        return $created;
    }

    private function createTransactionFromRule(RecurringRule $rule): Transaction
    {
        return Transaction::create([
            'user_id' => $rule->user_id,
            'category_id' => $rule->category_id,
            'type' => $rule->type,
            'amount' => $rule->amount,
            'currency_code' => $rule->currency_code,
            'date' => $rule->next_run_at->toDateString(),
            'comment' => $rule->comment,
            'is_recurring' => true,
            'recurring_rule_id' => $rule->id,
        ]);
    }
}
