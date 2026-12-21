<?php

use App\Contracts\InflationServiceInterface;
use App\Enums\RecurringInterval;
use App\Livewire\Settings\CategoriesList;
use App\Livewire\Settings\CategoryForm;
use App\Livewire\Transactions\TransactionForm;
use App\Livewire\Transactions\TransactionsList;
use App\Models\Category;
use App\Models\CpiCategory;
use App\Models\CpiValue;
use App\Models\RecurringRule;
use App\Models\Transaction;
use App\Models\User;
use App\Services\AnalyticsService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Laravel\Sanctum\Sanctum;
use Livewire\Livewire;

uses(RefreshDatabase::class);

function categoryOwner(bool $premium = false): User
{
    $factory = User::factory()->onboarded();

    if ($premium) {
        $factory = $factory->premium();
    }

    return $factory->create(['phone_verified_at' => now()]);
}

function systemExpense(string $name, string $icon = '🍽️', int $sortOrder = 1): Category
{
    return Category::factory()->system()->expense()->create([
        'name' => ['ru' => $name, 'en' => $name],
        'icon' => $icon,
        'sort_order' => $sortOrder,
    ]);
}

function seedCpi(string $code, float $monthly, ?Category $mappedTo = null): void
{
    CpiCategory::create([
        'code' => $code,
        'name' => $code,
        'mapping_to_app_category_id' => $mappedTo?->id,
    ]);

    for ($month = 1; $month <= 12; $month++) {
        CpiValue::create([
            'period' => Carbon::create(2026, $month, 1),
            'category_code' => $code,
            'value' => $monthly,
            'source' => 'test',
        ]);
    }
}

describe('inflation of an own category', function () {
    beforeEach(function () {
        $this->cafe = systemExpense('Кафе и рестораны');
        seedCpi('TOTAL', 100.50);
        seedCpi('SERVICES_CATERING', 101.50, $this->cafe);

        $this->user = categoryOwner(premium: true);
        $this->coffee = Category::factory()->ownedBy($this->user, $this->cafe)->create();

        Transaction::factory()->for($this->user)->create([
            'type' => 'expense',
            'category_id' => $this->coffee->id,
            'amount' => 100000,
            'date' => '2026-12-10',
        ]);
    });

    it('takes the rate of the system category it belongs to', function () {
        $personal = app(InflationServiceInterface::class)->calculatePersonalInflation(
            $this->user->id,
            Carbon::parse('2026-12-01'),
            Carbon::parse('2026-12-31'),
        );

        expect($personal)->toEqualWithDelta(pow(1.015, 12) - 1, 0.0001);
    });

    it('shows the rate of the system category in the breakdown', function () {
        $breakdown = app(AnalyticsService::class)->getPersonalInflationBreakdown(
            $this->user->id,
            Carbon::parse('2026-12-01'),
            Carbon::parse('2026-12-31'),
        )['breakdown'];

        expect($breakdown)->toHaveCount(1)
            ->and($breakdown[0]['category_id'])->toBe($this->coffee->id)
            ->and($breakdown[0]['category_cpi'])->toEqualWithDelta(pow(1.015, 12) - 1, 0.0001);
    });
});

describe('category form', function () {
    it('creates a category inside a system one with its type, savings flag and icon', function () {
        $savings = Category::factory()->system()->savings()->create(['icon' => '💰']);
        $user = categoryOwner();

        Livewire::actingAs($user)
            ->test(CategoryForm::class)
            ->set('name', '  Подушка  ')
            ->call('selectCategory', $savings->id)
            ->assertSet('icon', '💰')
            ->call('save')
            ->assertHasNoErrors()
            ->assertRedirect(route('settings.categories.index'));

        $own = Category::ownedBy($user->id)->sole();

        expect($own->localizedName())->toBe('Подушка')
            ->and($own->parent_id)->toBe($savings->id)
            ->and($own->type->value)->toBe('expense')
            ->and($own->is_savings)->toBeTrue()
            ->and($own->icon)->toBe('💰');
    });

    it('keeps an icon the user picked when the parent changes', function () {
        $cafe = systemExpense('Кафе и рестораны', '🍽️');
        $food = systemExpense('Продукты', '🛒');

        Livewire::actingAs(categoryOwner())
            ->test(CategoryForm::class)
            ->call('selectIcon', '🎁')
            ->call('selectCategory', $cafe->id)
            ->call('selectCategory', $food->id)
            ->assertSet('icon', '🎁');
    });

    it('rejects a name taken by a system or own category of the same type', function () {
        $cafe = systemExpense('Кафе и рестораны');
        $user = categoryOwner();
        Category::factory()->ownedBy($user, $cafe)->create(['name' => ['ru' => 'Кофе', 'en' => 'Кофе']]);

        Livewire::actingAs($user)
            ->test(CategoryForm::class)
            ->set('name', 'кафе и рестораны')
            ->call('selectCategory', $cafe->id)
            ->call('save')
            ->assertHasErrors('name');

        Livewire::actingAs($user)
            ->test(CategoryForm::class)
            ->set('name', 'КОФЕ')
            ->call('selectCategory', $cafe->id)
            ->call('save')
            ->assertHasErrors('name');
    });

    it('allows a name another user already has', function () {
        $cafe = systemExpense('Кафе и рестораны');
        Category::factory()->ownedBy(categoryOwner(), $cafe)->create(['name' => ['ru' => 'Кофе', 'en' => 'Кофе']]);

        Livewire::actingAs(categoryOwner())
            ->test(CategoryForm::class)
            ->set('name', 'Кофе')
            ->call('selectCategory', $cafe->id)
            ->call('save')
            ->assertHasNoErrors();
    });

    it('accepts only a system parent of the chosen type', function () {
        $user = categoryOwner();
        $salary = Category::factory()->system()->income()->create();
        $foreignOwn = Category::factory()->ownedBy(categoryOwner(), systemExpense('Кафе'))->create();

        foreach ([$salary, $foreignOwn] as $parent) {
            Livewire::actingAs($user)
                ->test(CategoryForm::class)
                ->set('name', 'Что-то')
                ->set('icon', '🎁')
                ->set('parentId', $parent->id)
                ->call('save')
                ->assertHasErrors('parentId');
        }
    });

    it('keeps free users within three own categories', function () {
        $cafe = systemExpense('Кафе и рестораны');
        $user = categoryOwner();
        Category::factory()->count(3)->ownedBy($user, $cafe)->create();

        Livewire::actingAs($user)
            ->test(CategoryForm::class)
            ->assertRedirect(route('settings.categories.index'));

        expect(Category::ownedBy($user->id)->count())->toBe(3);
    });

    it('lets premium users go up to twenty', function () {
        $cafe = systemExpense('Кафе и рестораны');
        $user = categoryOwner(premium: true);
        Category::factory()->count(19)->ownedBy($user, $cafe)->create();

        Livewire::actingAs($user)
            ->test(CategoryForm::class)
            ->set('name', 'Двадцатая')
            ->call('selectCategory', $cafe->id)
            ->call('save')
            ->assertHasNoErrors();

        Livewire::actingAs($user)
            ->test(CategoryForm::class)
            ->assertRedirect(route('settings.categories.index'));

        expect(Category::ownedBy($user->id)->count())->toBe(20);
    });

    it('moves transactions and repeats into the parent on delete', function () {
        $cafe = systemExpense('Кафе и рестораны');
        $user = categoryOwner();
        $coffee = Category::factory()->ownedBy($user, $cafe)->create();
        $transaction = Transaction::factory()->for($user)->create(['type' => 'expense', 'category_id' => $coffee->id]);
        $rule = RecurringRule::factory()->for($user)->create([
            'type' => 'expense',
            'category_id' => $coffee->id,
            'interval' => RecurringInterval::Monthly,
        ]);

        Livewire::actingAs($user)
            ->test(CategoryForm::class, ['category' => $coffee])
            ->call('delete')
            ->assertRedirect(route('settings.categories.index'));

        expect(Category::find($coffee->id))->toBeNull()
            ->and($transaction->fresh()->category_id)->toBe($cafe->id)
            ->and($rule->fresh()->category_id)->toBe($cafe->id);
    });

    it('does not open a category of another user or a system one', function () {
        $cafe = systemExpense('Кафе и рестораны');
        $foreign = Category::factory()->ownedBy(categoryOwner(), $cafe)->create();
        $user = categoryOwner();

        $this->actingAs($user)->get(route('settings.categories.edit', $foreign))->assertNotFound();
        $this->actingAs($user)->get(route('settings.categories.edit', $cafe))->assertNotFound();
    });
});

describe('categories list', function () {
    it('shows own categories with their parent and the limit', function () {
        $cafe = systemExpense('Кафе и рестораны');
        $user = categoryOwner();
        Category::factory()->ownedBy($user, $cafe)->create(['name' => ['ru' => 'Кофе с собой', 'en' => 'Coffee']]);

        Livewire::actingAs($user)
            ->test(CategoriesList::class)
            ->assertSee('Кофе с собой')
            ->assertSee('в «Кафе и рестораны»')
            ->assertSee('Использовано 1 из 3.');
    });

    it('is reachable from settings', function () {
        $this->actingAs(categoryOwner())
            ->get(route('settings.index'))
            ->assertSee(route('settings.categories.index'));
    });
});

describe('picking categories for transactions', function () {
    it('lists own categories right after their parent', function () {
        $food = systemExpense('Продукты', '🛒', 1);
        $cafe = systemExpense('Кафе и рестораны', '🍽️', 2);
        $user = categoryOwner();
        $coffee = Category::factory()->ownedBy($user, $food)->create(['name' => ['ru' => 'Магазин у дома', 'en' => 'x']]);
        Category::factory()->ownedBy(categoryOwner(), $food)->create();

        $ids = Category::forPicker($user->id, 'expense')->pluck('id')->all();

        expect($ids)->toBe([$food->id, $coffee->id, $cafe->id]);
    });

    it('rejects a category of another user in the transaction form', function () {
        $foreign = Category::factory()->ownedBy(categoryOwner(), systemExpense('Кафе'))->create();

        Livewire::actingAs(categoryOwner())
            ->test(TransactionForm::class)
            ->set('type', 'expense')
            ->set('amountDisplay', '100')
            ->call('selectCategory', $foreign->id)
            ->call('save')
            ->assertHasErrors('categoryId');

        expect(Transaction::count())->toBe(0);
    });

    it('rejects a category of another user in the API', function () {
        $foreign = Category::factory()->ownedBy(categoryOwner(), systemExpense('Кафе'))->create();
        $user = categoryOwner();
        $own = Category::factory()->ownedBy($user, systemExpense('Продукты', '🛒'))->create();
        Sanctum::actingAs($user);

        $this->postJson('/api/v1/transactions', [
            'type' => 'expense',
            'amount' => 5000,
            'category_id' => $foreign->id,
            'date' => now()->toDateString(),
        ])->assertUnprocessable()->assertJsonValidationErrors('category_id');

        $this->postJson('/api/v1/transactions', [
            'type' => 'expense',
            'amount' => 5000,
            'category_id' => $own->id,
            'date' => now()->toDateString(),
        ])->assertCreated();
    });
});

describe('categories API', function () {
    it('lists system categories with the user own ones after their parent', function () {
        $food = systemExpense('Продукты', '🛒', 1);
        $cafe = systemExpense('Кафе и рестораны', '🍽️', 2);
        $user = categoryOwner();
        $own = Category::factory()->ownedBy($user, $food)->create();
        Category::factory()->ownedBy(categoryOwner(), $food)->create();
        Sanctum::actingAs($user);

        $this->getJson('/api/v1/categories?type=expense')
            ->assertOk()
            ->assertJsonPath('data.*.id', [$food->id, $own->id, $cafe->id])
            ->assertJsonPath('data.1.parent_id', $food->id);
    });

    it('creates, updates and deletes an own category', function () {
        $cafe = systemExpense('Кафе и рестораны');
        $food = systemExpense('Продукты', '🛒');
        $user = categoryOwner();
        Sanctum::actingAs($user);

        $id = $this->postJson('/api/v1/categories', [
            'type' => 'expense',
            'name' => 'Кофе',
            'parent_id' => $cafe->id,
            'icon' => '🍽',
        ])->assertCreated()->assertJsonPath('data.parent_id', $cafe->id)->json('data.id');

        $this->putJson("/api/v1/categories/{$id}", [
            'name' => 'Перекусы',
            'parent_id' => $food->id,
            'icon' => '🛒',
        ])->assertOk()->assertJsonPath('data.parent_id', $food->id);

        $transaction = Transaction::factory()->for($user)->create(['type' => 'expense', 'category_id' => $id]);

        $this->deleteJson("/api/v1/categories/{$id}")->assertOk();

        expect(Category::find($id))->toBeNull()
            ->and($transaction->fresh()->category_id)->toBe($food->id);
    });

    it('validates the parent, the name and the icon', function () {
        $cafe = systemExpense('Кафе и рестораны');
        Sanctum::actingAs(categoryOwner());

        $this->postJson('/api/v1/categories', [
            'type' => 'income',
            'name' => 'кафе и рестораны',
            'parent_id' => $cafe->id,
            'icon' => 'not-an-icon',
        ])->assertUnprocessable()->assertJsonValidationErrors(['parent_id', 'icon']);

        $this->postJson('/api/v1/categories', [
            'type' => 'expense',
            'name' => 'КАФЕ И РЕСТОРАНЫ',
            'parent_id' => $cafe->id,
            'icon' => '🍽',
        ])->assertUnprocessable()->assertJsonValidationErrors(['name']);
    });

    it('refuses over the limit', function () {
        $cafe = systemExpense('Кафе и рестораны');
        $user = categoryOwner();
        Category::factory()->count(3)->ownedBy($user, $cafe)->create();
        Sanctum::actingAs($user);

        $this->postJson('/api/v1/categories', [
            'type' => 'expense',
            'name' => 'Четвёртая',
            'parent_id' => $cafe->id,
            'icon' => '🍽',
        ])->assertForbidden()->assertJsonPath('upgrade_url', route('settings.subscription'));
    });

    it('does not touch system or foreign categories', function () {
        $cafe = systemExpense('Кафе и рестораны');
        $foreign = Category::factory()->ownedBy(categoryOwner(), $cafe)->create();
        Sanctum::actingAs(categoryOwner());

        foreach ([$cafe, $foreign] as $category) {
            $this->putJson("/api/v1/categories/{$category->id}", [
                'name' => 'Новое',
                'parent_id' => $cafe->id,
                'icon' => '🍽',
            ])->assertForbidden();

            $this->deleteJson("/api/v1/categories/{$category->id}")->assertForbidden();
        }

        expect(Category::find($foreign->id))->not->toBeNull();
    });
});

describe('filtering transactions by category', function () {
    it('includes own categories when filtering by their system category', function () {
        $cafe = systemExpense('Кафе и рестораны');
        $food = systemExpense('Продукты', '🛒');
        $user = categoryOwner();
        $coffee = Category::factory()->ownedBy($user, $cafe)->create();

        $inCafe = Transaction::factory()->for($user)->create(['type' => 'expense', 'category_id' => $cafe->id]);
        $inCoffee = Transaction::factory()->for($user)->create(['type' => 'expense', 'category_id' => $coffee->id]);
        Transaction::factory()->for($user)->create(['type' => 'expense', 'category_id' => $food->id]);

        expect(Transaction::byCategory($cafe->id)->pluck('id')->sort()->values()->all())
            ->toBe(collect([$inCafe->id, $inCoffee->id])->sort()->values()->all())
            ->and(Transaction::byCategory($coffee->id)->pluck('id')->all())
            ->toBe([$inCoffee->id]);
    });
});

describe('small interface details', function () {
    it('suggests an income example on the income tab', function () {
        Livewire::actingAs(categoryOwner())
            ->test(CategoryForm::class)
            ->assertSee('Например, Кофе с собой')
            ->call('setType', 'income')
            ->assertSee('Например, Кешбэк')
            ->assertDontSee('Например, Кофе с собой');
    });

    it('hides the own category link in the transaction form once the limit is reached', function () {
        $cafe = systemExpense('Кафе и рестораны');
        $user = categoryOwner();
        Category::factory()->count(2)->ownedBy($user, $cafe)->create();

        Livewire::actingAs($user)
            ->test(TransactionForm::class)
            ->assertSee(route('settings.categories.create'));

        Category::factory()->ownedBy($user, $cafe)->create();

        Livewire::actingAs($user)
            ->test(TransactionForm::class)
            ->assertDontSee(route('settings.categories.create'));
    });

    it('shows totals of the filtered list on the transactions screen', function () {
        $cafe = systemExpense('Кафе и рестораны');
        $food = systemExpense('Продукты', '🛒');
        $user = categoryOwner();

        Transaction::factory()->for($user)->create(['type' => 'expense', 'category_id' => $cafe->id, 'amount' => 123400, 'date' => now()->toDateString()]);
        Transaction::factory()->for($user)->create(['type' => 'expense', 'category_id' => $food->id, 'amount' => 500000, 'date' => now()->toDateString()]);

        Livewire::actingAs($user)
            ->test(TransactionsList::class)
            ->assertSee('6 234')
            ->set('categoryId', $cafe->id)
            ->assertSee('1 234')
            ->assertDontSee('6 234');
    });
});
