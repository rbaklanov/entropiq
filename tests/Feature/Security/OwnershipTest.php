<?php

use App\Livewire\Dashboard;
use App\Livewire\Goals\GoalsList;
use App\Livewire\Settings\CategoryForm;
use App\Livewire\Transactions\RecurringRuleForm;
use App\Livewire\Transactions\RecurringRulesList;
use App\Livewire\Transactions\TransactionForm;
use App\Livewire\Transactions\TransactionsList;
use App\Models\AiAdvice;
use App\Models\Category;
use App\Models\Goal;
use App\Models\Payment;
use App\Models\RecurringRule;
use App\Models\Transaction;
use App\Models\User;
use App\Support\CategoryIcons;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Route as RoutingRoute;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Livewire\Component;
use Livewire\Livewire;
use Symfony\Component\Finder\SplFileInfo;

uses(RefreshDatabase::class);

function ownershipUser(): User
{
    return User::factory()->premium()->onboarded()->create(['phone_verified_at' => now()]);
}

function ownershipSystemExpense(): Category
{
    return Category::factory()->system()->expense()->create();
}

/**
 * Route parameter name => record of $owner bound to it.
 *
 * @return array<string, Closure(User): Model>
 */
function ownershipRecordFactories(): array
{
    $transaction = fn (User $owner) => Transaction::factory()->for($owner)->create([
        'category_id' => ownershipSystemExpense()->id,
        'type' => 'expense',
    ]);
    $rule = fn (User $owner) => RecurringRule::factory()->for($owner)->create([
        'category_id' => ownershipSystemExpense()->id,
        'type' => 'expense',
    ]);

    return [
        'advice' => fn (User $owner) => AiAdvice::factory()->for($owner)->create(),
        'category' => fn (User $owner) => Category::factory()->ownedBy($owner, ownershipSystemExpense())->create(),
        'goal' => fn (User $owner) => Goal::factory()->for($owner)->create(),
        'payment' => fn (User $owner) => Payment::factory()->for($owner)->create(),
        'recurring_rule' => $rule,
        'rule' => $rule,
        'transaction' => $transaction,
    ];
}

/**
 * Route parameters that are not records of a user, with the reason.
 *
 * @return array<string, string>
 */
function ownershipIgnoredParameters(): array
{
    return [
        'locale' => 'interface language code',
        'step' => 'onboarding step name',
        'user' => 'signed email verification link, covered in tests/Feature/Profile/EmailVerificationTest.php',
        'hash' => 'signed email verification link, covered in tests/Feature/Profile/EmailVerificationTest.php',
    ];
}

/**
 * Valid bodies, so validation cannot answer 422 before the ownership check runs.
 *
 * @return array<string, array<string, mixed>>
 */
function ownershipPayloads(): array
{
    return [
        'PUT api/v1/transactions/{transaction}' => ['comment' => 'hijacked'],
        'PATCH api/v1/transactions/{transaction}' => ['comment' => 'hijacked'],
        'PUT api/v1/goals/{goal}' => ['name' => 'hijacked'],
        'PATCH api/v1/goals/{goal}' => ['name' => 'hijacked'],
        'PUT api/v1/recurring-rules/{recurring_rule}' => ['comment' => 'hijacked'],
        'PATCH api/v1/recurring-rules/{recurring_rule}' => ['comment' => 'hijacked'],
        'POST api/v1/goals/{goal}/contribute' => ['amount' => 100_000],
        'POST api/v1/advice/{advice}/rate' => ['rating' => 1],
    ];
}

/** @return list<RoutingRoute> */
function ownershipAppRoutes(): array
{
    return collect(app('router')->getRoutes()->getRoutes())
        ->filter(fn (RoutingRoute $route) => ownershipIsAppRoute($route))
        ->filter(fn (RoutingRoute $route) => $route->parameterNames() !== [])
        ->values()
        ->all();
}

function ownershipIsAppRoute(RoutingRoute $route): bool
{
    if (str_starts_with($route->getActionName(), 'App\\')) {
        return true;
    }

    $uses = $route->getAction('uses');

    if (! $uses instanceof Closure) {
        return false;
    }

    return str_starts_with((string) (new ReflectionFunction($uses))->getFileName(), base_path('routes'));
}

function ownershipIsSigned(RoutingRoute $route): bool
{
    return collect($route->gatherMiddleware())->contains(
        fn (mixed $middleware) => is_string($middleware)
            && (str_starts_with($middleware, 'signed') || str_contains($middleware, 'ValidateSignature')),
    );
}

function ownershipUsesSanctum(RoutingRoute $route): bool
{
    return collect($route->gatherMiddleware())->contains(
        fn (mixed $middleware) => is_string($middleware) && str_starts_with($middleware, 'auth:') && str_contains($middleware, 'sanctum'),
    );
}

/** @param array<string, Model> $records */
function ownershipUrl(RoutingRoute $route, array $records): string
{
    $parameters = [];

    foreach ($records as $name => $record) {
        $parameters[$name] = $record->getAttribute($route->bindingFieldFor($name) ?? $record->getRouteKeyName());
    }

    if (ownershipIsSigned($route)) {
        return URL::signedRoute((string) $route->getName(), $parameters);
    }

    return app('url')->toRoute($route, $parameters, false);
}

/** @return array<string, mixed> */
function ownershipState(Model $record): array
{
    return $record->newQuery()->whereKey($record->getKey())->first()?->getAttributes() ?? [];
}

describe('routes', function () {
    it('knows every parameter of app routes', function () {
        $known = array_merge(array_keys(ownershipRecordFactories()), array_keys(ownershipIgnoredParameters()));
        $unknown = [];

        foreach (ownershipAppRoutes() as $route) {
            foreach (array_diff($route->parameterNames(), $known) as $parameter) {
                $unknown[] = implode('|', $route->methods()).' '.$route->uri()." {{$parameter}}";
            }
        }

        expect($unknown)->toBe([], 'Add these parameters to ownershipRecordFactories() or ownershipIgnoredParameters()');
    });

    it('does not let a user read or change another user\'s record', function () {
        config(['services.payments.driver' => 'fake']);

        $intruder = ownershipUser();
        $factories = ownershipRecordFactories();
        $payloads = ownershipPayloads();
        $failures = [];
        $checked = 0;

        foreach (ownershipAppRoutes() as $route) {
            $parameters = array_intersect($route->parameterNames(), array_keys($factories));

            if ($parameters === []) {
                continue;
            }

            foreach (array_diff($route->methods(), ['HEAD']) as $method) {
                $payload = $payloads["{$method} {$route->uri()}"] ?? [];
                $request = function (User $user, array $records) use ($route, $method, $payload): int {
                    $url = ownershipUrl($route, $records);

                    if (ownershipUsesSanctum($route)) {
                        Sanctum::actingAs($user);

                        return $this->json($method, $url, $payload)->status();
                    }

                    return $this->actingAs($user)->call($method, $url, $payload)->status();
                };
                $victim = ownershipUser();
                $records = [];
                $ownerRecords = [];

                foreach ($parameters as $parameter) {
                    $records[$parameter] = $factories[$parameter]($victim);
                    $ownerRecords[$parameter] = $factories[$parameter]($victim);
                }

                $before = array_map(fn (Model $record) => ownershipState($record), $records);
                $status = $request($intruder, $records);
                $after = array_map(fn (Model $record) => ownershipState($record), $records);
                $ownerStatus = $request($victim, $ownerRecords);
                $checked++;

                if (! in_array($status, [403, 404], true)) {
                    $failures[] = "{$method} {$route->uri()} answered {$status}, expected 403 or 404";
                }

                if (in_array($ownerStatus, [401, 403, 404], true)) {
                    $failures[] = "{$method} {$route->uri()} answered {$ownerStatus} to the owner too, so the denial proves nothing";
                }

                if ($after !== $before) {
                    $failures[] = "{$method} {$route->uri()} changed another user's record";
                }
            }
        }

        expect($failures)->toBe([])
            ->and($checked)->toBeGreaterThanOrEqual(28);
    });
});

/**
 * Every Livewire action argument and public property that carries an id from the browser.
 *
 * @return list<string>
 */
function ownershipLivewireIdInputs(): array
{
    $inputs = [];
    $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(app_path('Livewire')));

    foreach ($files as $file) {
        if ($file->getExtension() !== 'php') {
            continue;
        }

        $class = 'App\\'.str_replace(['/', '.php'], ['\\', ''], substr($file->getPathname(), strlen(app_path()) + 1));

        if (! class_exists($class) || ! is_subclass_of($class, Component::class)) {
            continue;
        }

        $reflection = new ReflectionClass($class);
        $short = substr($class, strlen('App\\Livewire\\'));

        foreach ($reflection->getMethods(ReflectionMethod::IS_PUBLIC) as $method) {
            if ($method->getDeclaringClass()->getName() !== $class || $method->getName() === 'mount') {
                continue;
            }

            foreach ($method->getParameters() as $parameter) {
                $resolvedFromContainer = $parameter->getType() instanceof ReflectionNamedType && ! $parameter->getType()->isBuiltin();

                if (! $resolvedFromContainer && ownershipMayCarryId($parameter->getName(), $parameter->getType())) {
                    $inputs[] = "{$short}::{$method->getName()}(\${$parameter->getName()})";
                }
            }
        }

        foreach ($reflection->getProperties(ReflectionProperty::IS_PUBLIC) as $property) {
            if ($property->getDeclaringClass()->getName() === $class && ownershipMayCarryId($property->getName(), $property->getType())) {
                $inputs[] = "{$short}::\${$property->getName()}";
            }
        }
    }

    sort($inputs);

    return $inputs;
}

function ownershipMayCarryId(string $name, ?ReflectionType $type): bool
{
    if (preg_match('/(^ids?|Ids?)$/', $name)) {
        return true;
    }

    if (array_key_exists(Str::singular(Str::snake($name)), ownershipRecordFactories())) {
        return true;
    }

    if (! $type instanceof ReflectionNamedType) {
        return true;
    }

    return in_array($type->getName(), ['int', 'array', 'mixed'], true);
}

describe('livewire', function () {
    it('covers every id that a component takes from the browser', function () {
        $covered = [
            'Dashboard::deleteTransaction($id)',
            'Goals\GoalsList::deleteGoal($id)',
            'Settings\CategoryForm::$categoryId',
            'Settings\CategoryForm::$parentId',
            'Settings\CategoryForm::selectCategory($id)',
            'Transactions\RecurringRuleForm::$categoryId',
            'Transactions\RecurringRuleForm::$ruleId',
            'Transactions\RecurringRuleForm::selectCategory($id)',
            'Transactions\RecurringRulesList::pause($id)',
            'Transactions\RecurringRulesList::resume($id)',
            'Transactions\TransactionForm::$categoryId',
            'Transactions\TransactionForm::$transactionId',
            'Transactions\TransactionForm::selectCategory($id)',
            'Transactions\TransactionsList::$categoryId',
            'Transactions\TransactionsList::deleteTransaction($id)',
        ];
        $linkOnlyToOwnerCheckedPage = [
            'Transactions\\TransactionForm::$recurringRuleId',
        ];
        $modelsLockedByLivewire = [
            'Advice\\AdviceDetail::$advice',
            'Goals\\GoalDetail::$goal',
        ];
        $notRecordIds = [
            'Advice\\AdviceDetail::rate($rating)',
            'Auth\\VerifyPage::$deliveryChecks',
            'Auth\\VerifyPage::$resendCooldown',
            'Goals\\GoalDetail::$contributeAmount',
            'Goals\\GoalDetail::$whatIfAmount',
            'Goals\\GoalForm::$initialAmount',
            'Goals\\GoalForm::$presetMonths',
            'Goals\\GoalForm::$step',
            'Goals\\GoalForm::$targetAmount',
            'Goals\\GoalForm::goToStep($step)',
            'Goals\\GoalForm::setPresetMonths($months)',
            'InflationCalculator::$loss',
            'InflationCalculator::$realValue',
            'Transactions\\RecurringRuleForm::$amount',
            'Transactions\\TransactionForm::$amount',
            'Transactions\\TransactionsList::$perPage',
            'Transactions\\TransactionsList::$periodOffset',
        ];
        $expected = [...$covered, ...$linkOnlyToOwnerCheckedPage, ...$modelsLockedByLivewire, ...$notRecordIds];
        sort($expected);

        expect(ownershipLivewireIdInputs())->toBe($expected, 'Cover the new id input with a test in this file and list it here');
    });

    it('has no Volt components that the inventory cannot see', function () {
        $volt = collect(File::allFiles(resource_path('views')))
            ->filter(fn (SplFileInfo $file) => preg_match('/new\s+class\b[^{]*extends\s+Component|Livewire\\\\Volt/', $file->getContents()) === 1)
            ->map(fn (SplFileInfo $file) => $file->getRelativePathname())
            ->values()
            ->all();

        expect($volt)->toBe([], 'Teach ownershipLivewireIdInputs() to read Volt components');
    });

    it('does not delete another user\'s transaction from the dashboard or the list', function (string $component) {
        $intruder = ownershipUser();
        $transaction = ownershipRecordFactories()['transaction'](ownershipUser());
        $before = ownershipState($transaction);

        Livewire::actingAs($intruder)->test($component)->call('deleteTransaction', $transaction->id);

        expect(ownershipState($transaction))->toBe($before);
    })->with([
        'dashboard' => [Dashboard::class],
        'list' => [TransactionsList::class],
    ]);

    it('does not delete another user\'s goal from the list', function () {
        $goal = Goal::factory()->for(ownershipUser())->create();

        Livewire::actingAs(ownershipUser())->test(GoalsList::class)->call('deleteGoal', $goal->id);

        expect(Goal::find($goal->id))->not->toBeNull();
    });

    it('does not pause or resume another user\'s recurring operation', function (string $action, bool $active) {
        $rule = ownershipRecordFactories()['rule'](ownershipUser());
        $rule->update(['is_active' => $active]);
        $before = ownershipState($rule);

        Livewire::actingAs(ownershipUser())->test(RecurringRulesList::class)->call($action, $rule->id);

        expect(ownershipState($rule))->toBe($before);
    })->with([
        'pause' => ['pause', true],
        'resume' => ['resume', false],
    ]);

    it('does not save or delete another user\'s transaction through a forged id', function () {
        $intruder = ownershipUser();
        $transaction = ownershipRecordFactories()['transaction'](ownershipUser());
        $before = ownershipState($transaction);

        Livewire::actingAs($intruder)->test(TransactionForm::class)
            ->set('transactionId', $transaction->id)
            ->set('amountDisplay', '100')
            ->set('categoryId', ownershipSystemExpense()->id)
            ->call('save')
            ->assertForbidden();

        Livewire::actingAs($intruder)->test(TransactionForm::class)
            ->set('transactionId', $transaction->id)
            ->call('delete')
            ->assertNotFound();

        expect(ownershipState($transaction))->toBe($before);
    });

    it('does not save or delete another user\'s recurring operation through a forged id', function () {
        $intruder = ownershipUser();
        $rule = ownershipRecordFactories()['rule'](ownershipUser());
        $before = ownershipState($rule);

        Livewire::actingAs($intruder)->test(RecurringRuleForm::class)
            ->set('ruleId', $rule->id)
            ->set('amountDisplay', '100')
            ->set('categoryId', ownershipSystemExpense()->id)
            ->call('save')
            ->assertNotFound();

        Livewire::actingAs($intruder)->test(RecurringRuleForm::class)
            ->set('ruleId', $rule->id)
            ->call('delete')
            ->assertNotFound();

        expect(ownershipState($rule))->toBe($before);
    });

    it('does not open another user\'s category through a forged id', function () {
        $category = ownershipRecordFactories()['category'](ownershipUser());

        Livewire::actingAs(ownershipUser())->test(CategoryForm::class)
            ->set('categoryId', $category->id)
            ->assertNotFound();
    });

    it('does not save or delete another user\'s category through a forged id', function (string $action) {
        $category = ownershipRecordFactories()['category'](ownershipUser());
        $before = ownershipState($category);
        $form = Livewire::actingAs(ownershipUser())->test(CategoryForm::class)->instance();
        $form->categoryId = $category->id;
        $form->name = 'Hijacked';
        $form->parentId = ownershipSystemExpense()->id;
        $form->icon = CategoryIcons::keys()[0];

        expect(fn () => app()->call([$form, $action]))->toThrow(ModelNotFoundException::class)
            ->and(ownershipState($category))->toBe($before);
    })->with(['save', 'delete']);

    it('does not accept another user\'s category in a form', function (string $component) {
        $intruder = ownershipUser();
        $foreign = ownershipRecordFactories()['category'](ownershipUser());

        Livewire::actingAs($intruder)->test($component)
            ->set('amountDisplay', '100')
            ->call('selectCategory', $foreign->id)
            ->call('save')
            ->assertHasErrors('categoryId');

        expect(Transaction::where('user_id', $intruder->id)->exists())->toBeFalse()
            ->and(RecurringRule::where('user_id', $intruder->id)->exists())->toBeFalse();
    })->with([
        'operation' => [TransactionForm::class],
        'recurring operation' => [RecurringRuleForm::class],
    ]);

    it('does not accept another user\'s category as the parent of a new category', function () {
        $intruder = ownershipUser();
        $foreign = ownershipRecordFactories()['category'](ownershipUser());

        Livewire::actingAs($intruder)->test(CategoryForm::class)
            ->set('name', 'Mine')
            ->call('selectCategory', $foreign->id)
            ->set('icon', CategoryIcons::keys()[0])
            ->call('save')
            ->assertHasErrors('parentId');

        expect(Category::where('user_id', $intruder->id)->exists())->toBeFalse();
    });

    it('does not show another user\'s operations when filtering by their category', function () {
        $victim = ownershipUser();
        $foreign = ownershipRecordFactories()['category']($victim);
        Transaction::factory()->for($victim)->create([
            'category_id' => $foreign->id,
            'type' => 'expense',
            'date' => now(),
            'comment' => 'victim secret',
        ]);

        Livewire::actingAs(ownershipUser())->test(TransactionsList::class)
            ->set('categoryId', $foreign->id)
            ->assertDontSee('victim secret');
    });
});

/** @return list<string> */
function ownershipRequestIdKeys(): array
{
    $keys = [];

    foreach ([app_path('Http/Requests'), app_path('Http/Controllers')] as $directory) {
        foreach (File::allFiles($directory) as $file) {
            preg_match_all("/'([a-z_]+_ids?)'/", $file->getContents(), $matches);
            $path = Str::after($file->getPathname(), app_path('Http').'/');

            foreach (array_unique($matches[1]) as $key) {
                $keys[] = "{$path} {$key}";
            }
        }
    }

    sort($keys);

    return $keys;
}

describe('request ids', function () {
    it('covers every id that requests and controllers read from input', function () {
        $covered = [
            'Controllers/Api/V1/CategoriesController.php parent_id',
            'Controllers/Api/V1/TransactionsController.php category_id',
            'Requests/StoreCategoryRequest.php parent_id',
            'Requests/StoreRecurringRuleRequest.php category_id',
            'Requests/StoreTransactionRequest.php category_id',
            'Requests/UpdateCategoryRequest.php parent_id',
            'Requests/UpdateRecurringRuleRequest.php category_id',
            'Requests/UpdateTransactionRequest.php category_id',
        ];
        $scopesQueryToCurrentUser = [
            'Controllers/Api/V1/AiAdviceController.php user_id',
        ];
        $signedRobokassaCallbackCoveredInCheckoutFlowTest = [
            'Controllers/Payments/RobokassaResultController.php inv_id',
            'Controllers/Payments/RobokassaResultController.php payment_id',
        ];
        $indexActionNotRouted = [
            'Controllers/TransactionsController.php category_id',
        ];
        $expected = [
            ...$covered,
            ...$scopesQueryToCurrentUser,
            ...$signedRobokassaCallbackCoveredInCheckoutFlowTest,
            ...$indexActionNotRouted,
        ];
        sort($expected);

        expect(ownershipRequestIdKeys())->toBe($expected, 'Cover the new id with a test in this file and list it here');
    });

    it('rejects another user\'s category sent in an API body', function () {
        $intruder = ownershipUser();
        $foreign = ownershipRecordFactories()['category'](ownershipUser());
        $transaction = ownershipRecordFactories()['transaction']($intruder);
        $rule = ownershipRecordFactories()['rule']($intruder);
        $category = ownershipRecordFactories()['category']($intruder);
        $icon = CategoryIcons::keys()[0];
        $cases = [
            ['POST', '/api/v1/transactions', ['type' => 'expense', 'amount' => 1000, 'category_id' => $foreign->id, 'date' => now()->toDateString()], 'category_id'],
            ['PUT', "/api/v1/transactions/{$transaction->id}", ['category_id' => $foreign->id], 'category_id'],
            ['POST', '/api/v1/recurring-rules', ['type' => 'expense', 'amount' => 1000, 'category_id' => $foreign->id, 'interval' => 'monthly', 'start_date' => now()->toDateString()], 'category_id'],
            ['PUT', "/api/v1/recurring-rules/{$rule->id}", ['category_id' => $foreign->id], 'category_id'],
            ['POST', '/api/v1/categories', ['type' => 'expense', 'name' => 'Mine', 'parent_id' => $foreign->id, 'icon' => $icon], 'parent_id'],
            ['PUT', "/api/v1/categories/{$category->id}", ['name' => 'Mine', 'parent_id' => $foreign->id, 'icon' => $icon], 'parent_id'],
        ];
        $before = [
            ownershipState($transaction),
            ownershipState($rule),
            ownershipState($category),
            Transaction::where('user_id', $intruder->id)->count(),
            RecurringRule::where('user_id', $intruder->id)->count(),
            Category::where('user_id', $intruder->id)->count(),
        ];

        Sanctum::actingAs($intruder);

        foreach ($cases as [$method, $url, $payload, $field]) {
            $this->json($method, $url, $payload)->assertUnprocessable()->assertJsonValidationErrors($field);
        }

        expect([
            ownershipState($transaction),
            ownershipState($rule),
            ownershipState($category),
            Transaction::where('user_id', $intruder->id)->count(),
            RecurringRule::where('user_id', $intruder->id)->count(),
            Category::where('user_id', $intruder->id)->count(),
        ])->toBe($before);
    });

    it('does not show another user\'s data when the API filter names their category', function () {
        $victim = ownershipUser();
        $foreign = Category::factory()->ownedBy($victim, ownershipSystemExpense())->create([
            'name' => ['ru' => 'Чужая категория', 'en' => 'Foreign category'],
        ]);
        Transaction::factory()->for($victim)->create([
            'category_id' => $foreign->id,
            'type' => 'expense',
            'date' => now(),
            'comment' => 'victim secret',
        ]);

        Sanctum::actingAs(ownershipUser());

        $this->getJson("/api/v1/transactions?category_id={$foreign->id}")
            ->assertOk()
            ->assertJsonCount(0, 'data')
            ->assertDontSee('victim secret')
            ->assertDontSee('Foreign category')
            ->assertDontSee('Чужая категория');
    });
});
