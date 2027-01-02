<?php

use App\Enums\RecurringInterval;
use App\Enums\SubscriptionPlan;
use App\Livewire\Settings\SettingsPage;
use App\Models\Category;
use App\Models\RecurringRule;
use App\Models\Subscription;
use App\Models\Transaction;
use App\Models\User;
use App\Models\VerificationCode;
use App\Services\RecurringService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Livewire\Livewire;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->category = Category::factory()->system()->expense()->create();
    $this->user = User::factory()->onboarded()->create([
        'phone_verified_at' => now(),
        'subscription_plan' => SubscriptionPlan::Monthly,
    ]);
    $this->subscription = Subscription::factory()->for($this->user)->create([
        'auto_renew' => true,
        'starts_at' => now()->subDays(10),
        'ends_at' => now()->addDays(20),
    ]);
    $this->rule = RecurringRule::factory()->for($this->user)->create([
        'category_id' => $this->category->id,
        'type' => 'expense',
        'next_run_at' => now()->addDay(),
    ]);
});

describe('deleting an account', function () {
    it('turns off auto renewal and recurring transactions from the settings page', function () {
        Livewire::actingAs($this->user)->test(SettingsPage::class)->call('deleteAccount');

        expect($this->user->fresh()->trashed())->toBeTrue()
            ->and($this->subscription->fresh()->auto_renew)->toBeFalse()
            ->and($this->rule->fresh()->is_active)->toBeFalse();
    });

    it('turns off auto renewal and recurring transactions through the API', function () {
        Sanctum::actingAs($this->user);

        $this->deleteJson('/api/v1/user')->assertOk();

        expect($this->user->fresh()->trashed())->toBeTrue()
            ->and($this->subscription->fresh()->auto_renew)->toBeFalse()
            ->and($this->rule->fresh()->is_active)->toBeFalse()
            ->and($this->user->tokens()->count())->toBe(0);
    });

    it('erases every sign in code sent to the phone and keeps the codes of other people', function (string $entryPoint) {
        $phone = $this->user->phone;
        VerificationCode::factory()->create(['phone' => $phone]);
        VerificationCode::factory()->verified()->create(['phone' => $phone]);
        VerificationCode::factory()->expired()->create(['phone' => $phone]);
        $other = VerificationCode::factory()->verified()->create();

        if ($entryPoint === 'api') {
            Sanctum::actingAs($this->user);
            $this->deleteJson('/api/v1/user')->assertOk();
        } else {
            Livewire::actingAs($this->user)->test(SettingsPage::class)->call('deleteAccount');
        }

        expect($this->user->fresh()->trashed())->toBeTrue()
            ->and(VerificationCode::pluck('id')->all())->toBe([$other->id]);
    })->with(['settings page', 'api']);
});

describe('recurring transactions of a deleted user', function () {
    it('are skipped while the rules of other users still run', function () {
        $this->rule->update(['next_run_at' => now()->subDay()]);
        $this->user->delete();

        $other = User::factory()->create();
        RecurringRule::factory()->for($other)->create([
            'category_id' => $this->category->id,
            'type' => 'expense',
            'interval' => RecurringInterval::Monthly,
            'next_run_at' => now()->subDay(),
        ]);

        app(RecurringService::class)->processDueRules();

        expect(Transaction::where('user_id', $this->user->id)->count())->toBe(0)
            ->and(Transaction::where('user_id', $other->id)->count())->toBe(1);
    });
});
