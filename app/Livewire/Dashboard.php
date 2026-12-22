<?php

namespace App\Livewire;

use App\Actions\DeleteTransaction;
use App\Contracts\AnalyticsServiceInterface;
use App\Contracts\GoalCalculationServiceInterface;
use App\Contracts\InflationServiceInterface;
use App\Contracts\SubscriptionServiceInterface;
use App\Enums\TransactionType;
use App\Livewire\Concerns\InteractsWithCurrentUser;
use App\Models\AiAdvice;
use App\Models\Category;
use App\Models\Goal;
use App\Models\Transaction;
use App\Models\User;
use App\Services\TransactionService;
use Illuminate\Support\Carbon;
use Illuminate\View\View;
use Livewire\Attributes\Layout;
use Livewire\Component;

#[Layout('components.layouts.app')]
class Dashboard extends Component
{
    use InteractsWithCurrentUser;

    private const RECENT_LIMIT = 5;

    private const TOP_CATEGORIES_LIMIT = 5;

    private function isAdviceLocked(SubscriptionServiceInterface $subscriptionService, User $user, ?AiAdvice $advice): bool
    {
        if ($advice === null) {
            return false;
        }

        $openAdviceId = $subscriptionService->openAdviceId($user);

        return $openAdviceId !== null && $openAdviceId !== $advice->id;
    }

    public function deleteTransaction(int $id, DeleteTransaction $deleteTransaction): void
    {
        $deleteTransaction->execute($this->currentUser(), $id);
    }

    public function render(): View
    {
        $service = app(TransactionService::class);
        $inflation = app(InflationServiceInterface::class);
        $calc = app(GoalCalculationServiceInterface::class);
        $user = $this->currentUser();
        $userId = $user->id;
        $subscriptionService = app(SubscriptionServiceInterface::class);

        $monthStart = Carbon::now()->startOfMonth();
        $monthEnd = Carbon::now()->endOfMonth();
        $yearStart = Carbon::now()->startOfYear();

        $monthlySummary = $service->getSummary($userId, $monthStart, $monthEnd);
        $topExpenses = $service->getByCategory($userId, $monthStart, $monthEnd, TransactionType::Expense);

        $recentTransactions = Transaction::where('user_id', $userId)
            ->with('category')
            ->orderByDesc('date')
            ->orderByDesc('id')
            ->limit(self::RECENT_LIMIT)
            ->get();

        $topCategories = collect($topExpenses)
            ->take(self::TOP_CATEGORIES_LIMIT)
            ->map(function (array $item) {
                $category = Category::find($item['category_id']);

                return [
                    'name' => $category ? $category->localizedName() : '—',
                    'icon' => $category ? $category->icon : '📦',
                    'total' => $item['total'],
                    'count' => $item['count'],
                ];
            });

        $totalExpense = $monthlySummary['expense'];
        $savingsRate = $monthlySummary['income'] > 0
            ? round(($monthlySummary['income'] - $monthlySummary['expense']) / $monthlySummary['income'] * 100)
            : 0;

        $nominalBalance = $monthlySummary['balance'];
        $nationalInflation = $inflation->getCurrentCpi();
        $personalInflation = $inflation->calculatePersonalInflation($userId, $yearStart->copy(), Carbon::now());

        $monthlyInflation = $nationalInflation / 12;
        $realBalance = (int) round($nominalBalance / (1 + $monthlyInflation));
        $inflationLoss = $nominalBalance - $realBalance;

        $goals = Goal::where('user_id', $userId)
            ->active()
            ->orderByDesc('created_at')
            ->get();

        $currentInflation = $calc->getCurrentAnnualInflation();

        $goalData = $goals->map(function (Goal $goal) use ($calc, $currentInflation) {
            $monthsLeft = $calc->getMonthsLeft($goal);
            $nominalProgress = $goal->progressPercent();
            $inflatedTarget = $goal->target_amount * $calc->inflationFactor($monthsLeft, $currentInflation);
            $realProgress = $inflatedTarget > 0
                ? min(100, (int) round($goal->current_amount / $inflatedTarget * 100))
                : $nominalProgress;

            return [
                'goal' => $goal,
                'monthly_payment' => $calc->requiredMonthlyPayment(
                    $goal->target_amount,
                    $goal->current_amount,
                    $monthsLeft,
                ),
                'completion_date' => $goal->target_date?->toDateString(),
                'real_progress' => $realProgress,
            ];
        });

        $savingsTrend = app(AnalyticsServiceInterface::class)
            ->getBalanceDynamics($userId, $yearStart->copy(), Carbon::now(), 'month');

        $dailyAdvice = AiAdvice::where('user_id', $userId)
            ->unread()
            ->orderByDesc('generated_at')
            ->first();

        return view('livewire.dashboard', [
            'monthlySummary' => $monthlySummary,
            'savingsTrend' => $savingsTrend,
            'recentTransactions' => $recentTransactions,
            'topCategories' => $topCategories,
            'totalExpense' => $totalExpense,
            'savingsRate' => $savingsRate,
            'nominalBalance' => $nominalBalance,
            'realBalance' => $realBalance,
            'inflationLoss' => $inflationLoss,
            'nationalInflation' => $nationalInflation,
            'personalInflation' => $personalInflation,
            'goalData' => $goalData,
            'dailyAdvice' => $dailyAdvice,
            'adviceTeaser' => ! $subscriptionService->isPremium($user),
            'adviceLocked' => $this->isAdviceLocked($subscriptionService, $user, $dailyAdvice),
        ]);
    }
}
