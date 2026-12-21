<?php

use App\Models\Goal;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

function subscriptionUser(bool $premium = false): array
{
    $user = $premium
        ? User::factory()->premium()->create(['phone_verified_at' => now()])
        : User::factory()->create(['phone_verified_at' => now()]);

    $token = $user->createToken('test')->plainTextToken;

    return [$user, $token];
}

function subHeaders(string $token): array
{
    return [
        'Authorization' => "Bearer {$token}",
        'Accept' => 'application/json',
    ];
}

describe('EnsurePremiumSubscription middleware', function () {
    it('blocks free user from premium API routes', function () {
        [$user, $token] = subscriptionUser(false);
        $goal = Goal::factory()->for($user)->create();

        $this->withHeaders(subHeaders($token))
            ->getJson("/api/v1/goals/{$goal->id}/scenarios")
            ->assertForbidden()
            ->assertJsonPath('message', __('subscription.premium_required'));
    });

    it('allows premium user to access premium API routes', function () {
        seedTotalCpiHistory();
        [$user, $token] = subscriptionUser(true);
        $goal = Goal::factory()->for($user)->create();

        $this->withHeaders(subHeaders($token))
            ->getJson("/api/v1/goals/{$goal->id}/scenarios")
            ->assertOk();
    });

    it('includes upgrade_url in forbidden response', function () {
        [$user, $token] = subscriptionUser(false);
        $goal = Goal::factory()->for($user)->create();

        $this->withHeaders(subHeaders($token))
            ->getJson("/api/v1/goals/{$goal->id}/scenarios")
            ->assertForbidden()
            ->assertJsonStructure(['message', 'upgrade_url']);
    });

    it('has no placeholder premium API routes', function (string $uri) {
        [, $token] = subscriptionUser(true);

        $this->withHeaders(subHeaders($token))
            ->getJson($uri)
            ->assertNotFound();
    })->with(['/api/v1/analytics/export', '/api/v1/advice/scenarios']);

    it('redirects free web user to subscription page', function () {
        $user = User::factory()->onboarded()->create(['phone_verified_at' => now()]);

        $this->actingAs($user)
            ->get('/analytics/export')
            ->assertRedirect(route('settings.subscription'));
    });
});
