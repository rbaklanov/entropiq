<?php

use App\Models\Category;
use App\Models\Transaction;
use App\Models\User;
use App\Services\ExportService;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Component;
use Livewire\Features\SupportFileUploads\MissingFileUploadsTraitException;

uses(RefreshDatabase::class);

describe('PDF export currency', function () {
    it('prints the ruble sign in a font that has it instead of RUB', function () {
        $html = view('pdf.transactions', [
            'transactions' => collect(),
            'income' => 150000,
            'expense' => 50000,
            'savings' => 0,
            'balance' => 100000,
            'currency' => 'RUB',
            'from' => null,
            'to' => null,
            'generatedAt' => now(),
        ])->render();

        expect($html)->toContain('1 500,00 <span class="currency">₽</span>')
            ->and($html)->toContain(".currency { font-family: 'DejaVu Sans'")
            ->and($html)->not->toContain(' RUB<');
    });

    it('embeds DejaVu Sans for the ruble sign in the generated PDF', function () {
        $user = User::factory()->create(['currency_code' => 'RUB']);

        ob_start();
        app(ExportService::class)->transactionsToPdf($user)->sendContent();
        $pdf = ob_get_clean();

        expect($pdf)->toStartWith('%PDF')
            ->and($pdf)->toContain('DejaVuSans');
    });

    it('keeps the code for other currencies', function () {
        $user = User::factory()->create();
        $category = Category::factory()->expense()->system()->create();
        Transaction::factory()->for($user)->expense()->create(['category_id' => $category->id, 'currency_code' => 'USD', 'amount' => 1000]);

        $html = view('pdf.transactions', [
            'transactions' => $user->transactions()->with('category')->get(),
            'income' => 0,
            'expense' => 1000,
            'savings' => 0,
            'balance' => -1000,
            'currency' => 'RUB',
            'from' => null,
            'to' => null,
            'generatedAt' => now(),
        ])->render();

        expect($html)->toContain('10,00 USD');
    });
});

describe('scanner noise in the log', function () {
    it('does not report file upload probes against components without uploads', function () {
        $component = new class extends Component
        {
            public function render(): string
            {
                return '<div></div>';
            }
        };

        expect(app(ExceptionHandler::class)->shouldReport(new MissingFileUploadsTraitException($component)))->toBeFalse();
    });
});
