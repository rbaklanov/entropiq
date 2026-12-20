<?php

use App\Contracts\AiAdviceServiceInterface;
use App\Livewire\Advice\AdviceDetail;
use App\Models\AiAdvice;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;

uses(RefreshDatabase::class);

describe('advice rating on the detail page', function () {
    beforeEach(function () {
        $this->user = User::factory()->onboarded()->premium()->create(['phone_verified_at' => now()]);
        $this->advice = AiAdvice::factory()->for($this->user)->create(['basis_data' => ['rule' => 'overspending']]);
    });

    it('saves a helpful or unhelpful rating', function (int $rating) {
        Livewire::actingAs($this->user)->test(AdviceDetail::class, ['advice' => $this->advice])
            ->call('rate', $rating);

        expect($this->advice->fresh()->rating)->toBe($rating);
    })->with([
        'helpful' => AiAdvice::RATING_HELPFUL,
        'unhelpful' => AiAdvice::RATING_UNHELPFUL,
    ]);

    it('ignores ratings outside the allowed values', function () {
        Livewire::actingAs($this->user)->test(AdviceDetail::class, ['advice' => $this->advice])
            ->call('rate', 5);

        expect($this->advice->fresh()->rating)->toBeNull();
    });
});

describe('muted rule note on the detail page', function () {
    beforeEach(function () {
        $this->user = User::factory()->onboarded()->premium()->create(['phone_verified_at' => now()]);
        $this->older = AiAdvice::factory()->for($this->user)->create([
            'basis_data' => ['rule' => 'overspending'],
            'rating' => AiAdvice::RATING_UNHELPFUL,
            'generated_at' => now()->subDays(3),
        ]);
        $this->advice = AiAdvice::factory()->for($this->user)->create([
            'basis_data' => ['rule' => 'overspending'],
            'generated_at' => now()->subDay(),
        ]);
    });

    it('tells the user that the second unhelpful rating mutes the rule', function () {
        Livewire::actingAs($this->user)->test(AdviceDetail::class, ['advice' => $this->advice])
            ->assertDontSee(__('advice.rule_muted'))
            ->call('rate', AiAdvice::RATING_UNHELPFUL)
            ->assertSee(__('advice.rule_muted'));
    });

    it('lifts the mute and hides the note after a helpful rating', function () {
        $this->advice->update(['rating' => AiAdvice::RATING_UNHELPFUL]);

        Livewire::actingAs($this->user)->test(AdviceDetail::class, ['advice' => $this->advice])
            ->assertSee(__('advice.rule_muted'))
            ->call('rate', AiAdvice::RATING_HELPFUL)
            ->assertDontSee(__('advice.rule_muted'));

        expect(app(AiAdviceServiceInterface::class)->isRuleMuted($this->user, 'overspending'))->toBeFalse();
    });

    it('does not show the note on an older advice that no longer decides the mute', function () {
        AiAdvice::factory()->for($this->user)->create([
            'basis_data' => ['rule' => 'overspending'],
            'rating' => AiAdvice::RATING_UNHELPFUL,
            'generated_at' => now(),
        ]);
        $this->advice->update(['rating' => AiAdvice::RATING_UNHELPFUL]);

        expect(app(AiAdviceServiceInterface::class)->isMutedBy($this->older->fresh()))->toBeFalse()
            ->and(app(AiAdviceServiceInterface::class)->isMutedBy($this->advice->fresh()))->toBeTrue();
    });

    it('does not show the note for another rule or a single unhelpful rating', function () {
        $other = AiAdvice::factory()->for($this->user)->create([
            'basis_data' => ['rule' => 'category_spike'],
            'rating' => AiAdvice::RATING_UNHELPFUL,
        ]);

        expect(app(AiAdviceServiceInterface::class)->isMutedBy($other))->toBeFalse();
    });
});
