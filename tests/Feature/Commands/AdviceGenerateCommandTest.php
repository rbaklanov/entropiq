<?php

use App\Enums\AdviceSource;
use App\Integrations\GigaChat\Requests\ChatCompletionRequest;
use App\Integrations\GigaChat\Requests\GetAccessTokenRequest;
use App\Mail\AdviceTemplatesAlertMail;
use App\Models\AiAdvice;
use App\Models\Category;
use App\Models\Transaction;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Mail;
use Saloon\Http\Faking\MockClient;
use Saloon\Http\Faking\MockResponse;

uses(RefreshDatabase::class);

describe('advice:generate command', function () {
    it('runs successfully with no users', function () {
        $this->artisan('advice:generate')
            ->assertSuccessful()
            ->expectsOutputToContain('Processing 0 user(s)');
    });

    it('processes all users by default', function () {
        User::factory()->count(3)->create();

        $this->artisan('advice:generate')
            ->assertSuccessful()
            ->expectsOutputToContain('Processing 3 user(s)');
    });

    it('processes single user with --user option', function () {
        $user = User::factory()->create();
        User::factory()->count(2)->create();

        $this->artisan("advice:generate --user={$user->id}")
            ->assertSuccessful()
            ->expectsOutputToContain('Processing 1 user(s)');
    });

    it('generates and persists advice when rules trigger', function () {
        Carbon::setTestNow('2026-04-15');

        $user = User::factory()->create();
        $category = Category::factory()->expense()->system()->create();
        $incomeCategory = Category::factory()->income()->system()->create();

        Transaction::factory()->for($user)->income()->create([
            'category_id' => $incomeCategory->id,
            'amount' => 50000,
            'date' => Carbon::create(2026, 4, 5),
        ]);
        Transaction::factory()->for($user)->expense()->create([
            'category_id' => $category->id,
            'amount' => 80000,
            'date' => Carbon::create(2026, 4, 5),
        ]);

        $this->artisan("advice:generate --user={$user->id}")
            ->assertSuccessful()
            ->expectsOutputToContain('Generated 1 advice(s)');

        expect(AiAdvice::where('user_id', $user->id)->count())->toBe(1);

        Carbon::setTestNow();
    });

    it('says there is no new advice when the user has insufficient data', function () {
        $user = User::factory()->create();

        $this->artisan("advice:generate --user={$user->id}")
            ->assertSuccessful()
            ->expectsOutputToContain('no new advice');
    });

    it('generates advice via GigaChat driver when gigachat is configured', function () {
        config([
            'services.llm.driver' => 'gigachat',
            'services.gigachat.client_id' => 'test-id',
            'services.gigachat.client_secret' => 'test-secret',
        ]);

        MockClient::global([
            GetAccessTokenRequest::class => MockResponse::make([
                'access_token' => 'mock-token',
                'expires_at' => (time() + 3600) * 1000,
            ]),
            ChatCompletionRequest::class => MockResponse::make([
                'choices' => [
                    [
                        'message' => [
                            'content' => json_encode([
                                'title' => 'GigaChat совет',
                                'body' => 'Снизьте расходы на развлечения.',
                            ]),
                        ],
                    ],
                ],
            ]),
        ]);

        Carbon::setTestNow('2026-04-15');

        $user = User::factory()->create();
        $category = Category::factory()->expense()->system()->create();
        $incomeCategory = Category::factory()->income()->system()->create();

        Transaction::factory()->for($user)->income()->create([
            'category_id' => $incomeCategory->id,
            'amount' => 50000,
            'date' => Carbon::create(2026, 4, 5),
        ]);
        Transaction::factory()->for($user)->expense()->create([
            'category_id' => $category->id,
            'amount' => 80000,
            'date' => Carbon::create(2026, 4, 5),
        ]);

        $this->artisan("advice:generate --user={$user->id}")
            ->assertSuccessful()
            ->expectsOutputToContain('GigaChat совет');

        $advice = AiAdvice::where('user_id', $user->id)->first();
        expect($advice)->not->toBeNull()
            ->and($advice->title)->toBe('GigaChat совет')
            ->and($advice->body)->toBe('Снизьте расходы на развлечения.')
            ->and($advice->source)->toBe(AdviceSource::Llm);

        Carbon::setTestNow();
        MockClient::destroyGlobal();
    });
});

describe('advice:generate template share alert', function () {
    beforeEach(function () {
        Mail::fake();
        config([
            'services.llm.driver' => 'gigachat',
            'services.admin.email' => 'admin@example.com',
        ]);
        $this->owner = User::factory()->create();
    });

    it('alerts when templates made over half of the advice in the last day', function () {
        AiAdvice::factory()->for($this->owner)->template()->count(2)->create(['generated_at' => now()->subHours(2)]);
        AiAdvice::factory()->for($this->owner)->create(['generated_at' => now()->subHours(2)]);

        $this->artisan('advice:generate')
            ->assertSuccessful()
            ->expectsOutputToContain('Templates made 2 of 3 advice(s) in the last day.');

        Mail::assertSent(AdviceTemplatesAlertMail::class, fn (AdviceTemplatesAlertMail $mail) => $mail->hasTo('admin@example.com')
            && $mail->templates === 2
            && $mail->total === 3);
    });

    it('stays quiet when templates made half or less', function () {
        AiAdvice::factory()->for($this->owner)->template()->create(['generated_at' => now()->subHours(2)]);
        AiAdvice::factory()->for($this->owner)->create(['generated_at' => now()->subHours(2)]);

        $this->artisan('advice:generate')->assertSuccessful();

        Mail::assertNothingSent();
    });

    it('ignores advice older than a day or without a recorded source', function () {
        AiAdvice::factory()->for($this->owner)->template()->count(3)->create(['generated_at' => now()->subDays(2)]);
        AiAdvice::factory()->for($this->owner)->count(3)->create(['generated_at' => now()->subHours(2), 'source' => null]);
        AiAdvice::factory()->for($this->owner)->create(['generated_at' => now()->subHours(2)]);

        $this->artisan('advice:generate')->assertSuccessful();

        Mail::assertNothingSent();
    });

    it('does not alert when the template driver is configured on purpose', function () {
        config(['services.llm.driver' => 'fake']);
        AiAdvice::factory()->for($this->owner)->template()->count(2)->create(['generated_at' => now()->subHours(2)]);

        $this->artisan('advice:generate')->assertSuccessful();

        Mail::assertNothingSent();
    });

    it('does not alert on a run for a single user', function () {
        $user = User::factory()->create();
        AiAdvice::factory()->for($this->owner)->template()->count(2)->create(['generated_at' => now()->subHours(2)]);

        $this->artisan("advice:generate --user={$user->id}")->assertSuccessful();

        Mail::assertNothingSent();
    });

    it('sends at most one alert a day', function () {
        AiAdvice::factory()->for($this->owner)->template()->count(2)->create(['generated_at' => now()->subHours(2)]);

        $this->artisan('advice:generate')->assertSuccessful();
        $this->artisan('advice:generate')->assertSuccessful();

        Mail::assertSent(AdviceTemplatesAlertMail::class, 1);
    });

    it('renders the share, the period and where to look', function () {
        $mail = new AdviceTemplatesAlertMail(3, 4, Carbon::create(2026, 12, 19, 0, 5), Carbon::create(2026, 12, 20, 0, 5));

        $mail->assertSeeInHtml('3 из 4 (75%)');
        $mail->assertSeeInHtml('19.12.2026 00:05');
        $mail->assertSeeInHtml('storage/logs/laravel-*.log');
        $mail->assertSeeInHtml('docker exec -u www-data entropiq-prod-app php artisan advice:stats --days=1');
        $mail->assertDontSeeInHtml('storage/logs/laravel.log');
    });
});
