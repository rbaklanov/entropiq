<?php

use App\Models\VerificationCode;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

describe('verification code retention', function () {
    it('removes codes that expired more than a day ago and keeps the rest', function () {
        $this->freezeSecond();

        VerificationCode::factory()->create(['expires_at' => now()->subHours(24)->subSecond()]);
        VerificationCode::factory()->verified()->create(['expires_at' => now()->subHours(24)->subSecond()]);
        $recent = VerificationCode::factory()->verified()->create(['expires_at' => now()->subHours(24)]);
        $active = VerificationCode::factory()->create();

        $this->artisan('model:prune', ['--model' => [VerificationCode::class]])->assertSuccessful();

        expect(VerificationCode::orderBy('id')->pluck('id')->all())->toBe([$recent->id, $active->id]);
    });

    it('is scheduled every day', function () {
        $event = collect(app(Schedule::class)->events())
            ->first(fn (Event $event) => str_contains((string) $event->command, 'model:prune'));

        expect($event)->not->toBeNull()
            ->and($event->command)->toContain('VerificationCode')
            ->and($event->expression)->toBe('0 0 * * *');
    });
});
