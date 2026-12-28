<?php

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Log;
use Illuminate\Testing\TestResponse;
use Livewire\Mechanisms\HandleRequests\HandleRequests;

uses(RefreshDatabase::class);

/** @return array<string, mixed> */
function calculatorSnapshot(): array
{
    $html = test()->get(route('landing'))->assertOk()->getContent();

    preg_match_all('/wire:snapshot="([^"]+)"/', (string) $html, $matches);

    foreach ($matches[1] as $encoded) {
        $snapshot = json_decode(html_entity_decode($encoded), true);

        if (($snapshot['memo']['name'] ?? null) === 'inflation-calculator') {
            return $snapshot;
        }
    }

    throw new RuntimeException('Inflation calculator is not on the landing page.');
}

/**
 * @param  array<string, mixed>  $snapshot
 * @param  array<string, mixed>  $updates
 * @param  array<int, array<string, mixed>>  $calls
 */
function sendLivewireUpdate(array $snapshot, array $updates = [], array $calls = []): TestResponse
{
    return test()->withHeader('X-Livewire', '1')->postJson(app(HandleRequests::class)->getUpdateUri(), [
        '_token' => csrf_token(),
        'components' => [[
            'snapshot' => json_encode($snapshot),
            'updates' => $updates,
            'calls' => $calls,
        ]],
    ]);
}

beforeEach(function () {
    config(['app.debug' => false]);
    Log::spy();
});

describe('forged Livewire requests', function () {
    it('answers a valid update normally', function () {
        sendLivewireUpdate(calculatorSnapshot(), ['amountInput' => '1000'])->assertOk();
    });

    it('answers a snapshot with a wrong checksum with 419 and logs nothing', function () {
        $snapshot = calculatorSnapshot();
        $snapshot['data']['period'] = '10y';

        sendLivewireUpdate($snapshot)->assertStatus(419);

        Log::shouldNotHaveReceived('error');
    });

    it('answers an array assigned to a string property with 419 and logs nothing', function () {
        sendLivewireUpdate(calculatorSnapshot(), ['amountInput' => ['x' => 'y']])->assertStatus(419);

        Log::shouldNotHaveReceived('error');
    });

    it('answers a file upload to a component without uploads with 400 and logs nothing', function () {
        sendLivewireUpdate(calculatorSnapshot(), [], [
            ['method' => '_startUpload', 'params' => ['amountInput', [['name' => 'a.php', 'size' => 1, 'type' => 'text/plain']], false], 'metadata' => []],
        ])->assertStatus(400);

        Log::shouldNotHaveReceived('error');
    });
});
