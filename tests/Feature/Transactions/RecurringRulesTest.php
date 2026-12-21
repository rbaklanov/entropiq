<?php

use App\Contracts\RecurringServiceInterface;
use App\Enums\RecurringInterval;
use App\Livewire\Transactions\RecurringRuleForm;
use App\Livewire\Transactions\RecurringRulesList;
use App\Livewire\Transactions\TransactionForm;
use App\Models\Category;
use App\Models\RecurringRule;
use App\Models\Transaction;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Laravel\Sanctum\Sanctum;
use Livewire\Livewire;

uses(RefreshDatabase::class);

function recurringOwner(bool $premium = true): User
{
    $factory = User::factory()->onboarded();

    if ($premium) {
        $factory = $factory->premium();
    }

    return $factory->create(['phone_verified_at' => now()]);
}

function recurringRuleFor(User $user, array $attributes = []): RecurringRule
{
    return RecurringRule::factory()->for($user)->create([
        'type' => 'expense',
        'category_id' => Category::factory()->system()->expense()->create()->id,
        'interval' => RecurringInterval::Monthly,
        'next_run_at' => Carbon::parse('2027-01-15'),
        'anchor_day' => 15,
        ...$attributes,
    ]);
}

beforeEach(function () {
    $this->travelTo(Carbon::parse('2027-01-10 12:00:00'));
});

describe('recurring transaction from the transaction form', function () {
    it('creates the entered transaction once and repeats it from the next period', function () {
        $user = recurringOwner();
        $category = Category::factory()->expense()->create();

        Livewire::actingAs($user)
            ->test(TransactionForm::class)
            ->set('amount', 120000)
            ->set('categoryId', $category->id)
            ->set('date', '2027-01-10')
            ->set('isRecurring', true)
            ->set('recurringInterval', 'monthly')
            ->call('save')
            ->assertRedirect(route('transactions.index'));

        $rule = RecurringRule::sole();
        $transaction = Transaction::sole();

        expect($transaction->recurring_rule_id)->toBe($rule->id)
            ->and($transaction->is_recurring)->toBeTrue()
            ->and($transaction->date->toDateString())->toBe('2027-01-10')
            ->and($rule->next_run_at->toDateString())->toBe('2027-02-10');

        $this->travelTo(Carbon::parse('2027-01-11 00:00:00'));
        app(RecurringServiceInterface::class)->processDueRules();

        expect(Transaction::count())->toBe(1);
    });

    it('adds the periods between a past date and today at once', function () {
        $user = recurringOwner();
        $category = Category::factory()->expense()->create();

        Livewire::actingAs($user)
            ->test(TransactionForm::class)
            ->set('amount', 50000)
            ->set('categoryId', $category->id)
            ->set('date', '2026-11-10')
            ->set('isRecurring', true)
            ->set('recurringInterval', 'monthly')
            ->call('save');

        expect(Transaction::orderBy('date')->pluck('date')->map->toDateString()->all())
            ->toBe(['2026-11-10', '2026-12-10', '2027-01-10'])
            ->and(RecurringRule::sole()->next_run_at->toDateString())->toBe('2027-02-10');
    });

    it('shows a link to the rule when editing a transaction created by it', function () {
        $user = recurringOwner();
        $rule = recurringRuleFor($user);
        $transaction = Transaction::factory()->for($user)->create([
            'category_id' => $rule->category_id,
            'recurring_rule_id' => $rule->id,
            'is_recurring' => true,
        ]);

        Livewire::actingAs($user)
            ->test(TransactionForm::class, ['transaction' => $transaction->id])
            ->assertSee(__('recurring.created_by_rule'))
            ->assertSee(route('recurring.edit', $rule));
    });

    it('shows kopecks with a leading zero when editing', function () {
        $user = recurringOwner();
        $transaction = Transaction::factory()->for($user)->create([
            'category_id' => Category::factory()->expense()->create()->id,
            'amount' => 105,
        ]);

        Livewire::actingAs($user)
            ->test(TransactionForm::class, ['transaction' => $transaction->id])
            ->assertSet('amountDisplay', '1.05');
    });
});

describe('next run date', function () {
    it('keeps the 31st across short months', function () {
        $rule = recurringRuleFor(recurringOwner(), [
            'next_run_at' => Carbon::parse('2027-01-31'),
            'anchor_day' => 31,
        ]);

        $dates = [];
        foreach (range(1, 3) as $step) {
            $rule->next_run_at = $rule->calculateNextRunAt();
            $dates[] = $rule->next_run_at->toDateString();
        }

        expect($dates)->toBe(['2027-02-28', '2027-03-31', '2027-04-30']);
    });

    it('returns to the 29th of February in leap years', function () {
        $rule = recurringRuleFor(recurringOwner(), [
            'interval' => RecurringInterval::Yearly,
            'next_run_at' => Carbon::parse('2028-02-29'),
            'anchor_day' => 29,
        ]);

        $dates = [];
        foreach (range(1, 4) as $step) {
            $rule->next_run_at = $rule->calculateNextRunAt();
            $dates[] = $rule->next_run_at->toDateString();
        }

        expect($dates)->toBe(['2029-02-28', '2030-02-28', '2031-02-28', '2032-02-29']);
    });
});

describe('Free monthly limit', function () {
    it('skips an occurrence over the limit and moves the rule on', function () {
        $user = recurringOwner(premium: false);
        $rule = recurringRuleFor($user, [
            'next_run_at' => Carbon::parse('2027-01-10'),
            'anchor_day' => 10,
        ]);
        Transaction::factory()->count(50)->for($user)->create([
            'category_id' => $rule->category_id,
            'date' => '2027-01-05',
        ]);

        $created = app(RecurringServiceInterface::class)->processDueRules();

        expect($created)->toBeEmpty()
            ->and(Transaction::where('recurring_rule_id', $rule->id)->exists())->toBeFalse()
            ->and($rule->fresh()->next_run_at->toDateString())->toBe('2027-02-10');
    });

    it('counts the limit by the month of the occurrence', function () {
        $user = recurringOwner(premium: false);
        $rule = recurringRuleFor($user, [
            'next_run_at' => Carbon::parse('2026-12-10'),
            'anchor_day' => 10,
        ]);
        Transaction::factory()->count(50)->for($user)->create([
            'category_id' => $rule->category_id,
            'date' => '2026-12-05',
        ]);

        app(RecurringServiceInterface::class)->processDueRules();

        expect(Transaction::where('recurring_rule_id', $rule->id)->pluck('date')->map->toDateString()->all())
            ->toBe(['2027-01-10']);
    });
});

describe('rules list', function () {
    it('shows only the user rules', function () {
        $user = recurringOwner();
        recurringRuleFor($user, ['comment' => 'Аренда квартиры']);
        recurringRuleFor(recurringOwner(), ['comment' => 'Чужое правило']);

        $this->actingAs($user)
            ->get(route('recurring.index'))
            ->assertOk()
            ->assertSee('Аренда квартиры')
            ->assertDontSee('Чужое правило');
    });

    it('links to the rules from the transactions list', function () {
        $this->actingAs(recurringOwner())
            ->get(route('transactions.index'))
            ->assertSee(route('recurring.index'));
    });

    it('pauses a rule', function () {
        $user = recurringOwner();
        $rule = recurringRuleFor($user);

        Livewire::actingAs($user)
            ->test(RecurringRulesList::class)
            ->call('pause', $rule->id)
            ->assertSee(__('recurring.paused'));

        expect($rule->fresh()->is_active)->toBeFalse();
    });

    it('resumes a rule from today without the missed periods', function () {
        $user = recurringOwner();
        $rule = recurringRuleFor($user, [
            'is_active' => false,
            'next_run_at' => Carbon::parse('2026-10-15'),
        ]);

        Livewire::actingAs($user)
            ->test(RecurringRulesList::class)
            ->call('resume', $rule->id);

        $rule->refresh();
        expect($rule->is_active)->toBeTrue()
            ->and($rule->next_run_at->toDateString())->toBe('2027-01-15');

        app(RecurringServiceInterface::class)->processDueRules();
        expect(Transaction::count())->toBe(0);
    });

    it('ignores a rule of another user', function () {
        $rule = recurringRuleFor(recurringOwner());

        Livewire::actingAs(recurringOwner())
            ->test(RecurringRulesList::class)
            ->call('pause', $rule->id);

        expect($rule->fresh()->is_active)->toBeTrue();
    });
});

describe('rule form', function () {
    it('creates a rule starting today with its first transaction', function () {
        $user = recurringOwner();
        $category = Category::factory()->system()->income()->create();

        Livewire::actingAs($user)
            ->test(RecurringRuleForm::class)
            ->call('setType', 'income')
            ->set('amountDisplay', '85000')
            ->call('selectCategory', $category->id)
            ->set('interval', 'monthly')
            ->set('date', '2027-01-10')
            ->set('comment', 'Зарплата')
            ->call('save')
            ->assertHasNoErrors()
            ->assertRedirect(route('recurring.index'));

        $rule = RecurringRule::sole();
        expect($rule->amount)->toBe(8_500_000)
            ->and($rule->anchor_day)->toBe(10)
            ->and($rule->next_run_at->toDateString())->toBe('2027-02-10')
            ->and(Transaction::sole()->recurring_rule_id)->toBe($rule->id);
    });

    it('does not create a transaction for a future start', function () {
        $user = recurringOwner();
        $category = Category::factory()->system()->expense()->create();

        Livewire::actingAs($user)
            ->test(RecurringRuleForm::class)
            ->set('amountDisplay', '1000')
            ->call('selectCategory', $category->id)
            ->set('date', '2027-02-05')
            ->call('save')
            ->assertHasNoErrors();

        expect(RecurringRule::sole()->next_run_at->toDateString())->toBe('2027-02-05')
            ->and(Transaction::count())->toBe(0);
    });

    it('rejects a category of another user', function () {
        $foreign = Category::factory()->ownedBy(recurringOwner(), Category::factory()->expense()->create())->create();

        Livewire::actingAs(recurringOwner())
            ->test(RecurringRuleForm::class)
            ->set('amountDisplay', '1000')
            ->call('selectCategory', $foreign->id)
            ->call('save')
            ->assertHasErrors('categoryId');
    });

    it('rejects a category of the other type', function () {
        Livewire::actingAs(recurringOwner())
            ->test(RecurringRuleForm::class)
            ->set('amountDisplay', '1000')
            ->call('selectCategory', Category::factory()->system()->income()->create()->id)
            ->call('save')
            ->assertHasErrors('categoryId');

        expect(RecurringRule::count())->toBe(0);
    });

    it('updates a rule and moves the day it returns to', function () {
        $user = recurringOwner();
        $rule = recurringRuleFor($user);

        Livewire::actingAs($user)
            ->test(RecurringRuleForm::class, ['rule' => $rule])
            ->assertSet('amountDisplay', number_format($rule->amount / 100, $rule->amount % 100 ? 2 : 0, '.', ' '))
            ->set('amountDisplay', '2500')
            ->set('date', '2027-01-31')
            ->call('save')
            ->assertHasNoErrors();

        $rule->refresh();
        expect($rule->amount)->toBe(250000)
            ->and($rule->anchor_day)->toBe(31)
            ->and($rule->next_run_at->toDateString())->toBe('2027-01-31');
    });

    it('deletes a rule and keeps its transactions', function () {
        $user = recurringOwner();
        $rule = recurringRuleFor($user);
        $transaction = Transaction::factory()->for($user)->create([
            'category_id' => $rule->category_id,
            'recurring_rule_id' => $rule->id,
        ]);

        Livewire::actingAs($user)
            ->test(RecurringRuleForm::class, ['rule' => $rule])
            ->call('delete')
            ->assertRedirect(route('recurring.index'));

        $this->assertModelMissing($rule);
        expect($transaction->fresh()->recurring_rule_id)->toBeNull();
    });

    it('forbids opening a rule of another user', function () {
        $rule = recurringRuleFor(recurringOwner());

        $this->actingAs(recurringOwner())
            ->get(route('recurring.edit', $rule))
            ->assertForbidden();
    });
});

describe('recurring rules API', function () {
    it('creates the due transactions when a rule starts in the past', function () {
        $user = recurringOwner();
        Sanctum::actingAs($user);
        $category = Category::factory()->expense()->create();

        $this->postJson('/api/v1/recurring-rules', [
            'type' => 'expense',
            'amount' => 1000,
            'category_id' => $category->id,
            'interval' => 'monthly',
            'start_date' => '2026-12-10',
        ])->assertCreated();

        expect(Transaction::count())->toBe(2)
            ->and(RecurringRule::sole()->next_run_at->toDateString())->toBe('2027-02-10');
    });

    it('moves the day it returns to when the next run changes', function () {
        $user = recurringOwner();
        Sanctum::actingAs($user);
        $rule = recurringRuleFor($user);

        $this->putJson("/api/v1/recurring-rules/{$rule->id}", ['next_run_at' => '2027-01-30'])
            ->assertOk()
            ->assertJsonPath('data.next_run_at', '2027-01-30');

        expect($rule->fresh()->anchor_day)->toBe(30);
    });
});
