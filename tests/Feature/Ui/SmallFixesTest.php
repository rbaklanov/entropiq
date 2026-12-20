<?php

use App\Models\Category;
use App\Models\Transaction;
use App\Models\User;
use App\Services\ExportService;
use Barryvdh\DomPDF\Facade\Pdf;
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
            'totalCount' => 0,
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
            'totalCount' => 0,
            'from' => null,
            'to' => null,
            'generatedAt' => now(),
        ])->render();

        expect($html)->toContain('10,00 USD');
    });
});

describe('PDF export of many transactions', function () {
    it('splits rows into tables of 100 with one header and the same column grid', function () {
        $user = User::factory()->create();
        $category = Category::factory()->expense()->system()->create();
        Transaction::factory()->for($user)->expense()->count(250)->create(['category_id' => $category->id]);

        $html = view('pdf.transactions', [
            'transactions' => $user->transactions()->with('category')->get(),
            'income' => 0,
            'expense' => 0,
            'savings' => 0,
            'balance' => 0,
            'currency' => 'RUB',
            'totalCount' => 0,
            'from' => null,
            'to' => null,
            'generatedAt' => now(),
        ])->render();

        expect(substr_count($html, '<table class="rows'))->toBe(3)
            ->and(substr_count($html, '<table class="rows first"'))->toBe(1)
            ->and(substr_count($html, '<thead>'))->toBe(1)
            ->and(substr_count($html, '<colgroup>'))->toBe(3)
            ->and(substr_count($html, '<tr>'))->toBe(1 + 1 + 250);
    });
});

describe('PDF export row limit', function () {
    it('lists only the latest rows but keeps totals over all transactions', function () {
        $user = User::factory()->create();
        $category = Category::factory()->expense()->system()->create();
        Transaction::factory()->for($user)->expense()->count(ExportService::PDF_MAX_ROWS + 1)->create(['category_id' => $category->id, 'amount' => 100]);
        Pdf::spy();

        app(ExportService::class)->transactionsToPdf($user);

        Pdf::shouldHaveReceived('loadView')->once()->withArgs(fn (string $view, array $data) => $data['transactions']->count() === ExportService::PDF_MAX_ROWS
            && $data['totalCount'] === ExportService::PDF_MAX_ROWS + 1
            && $data['expense'] === (ExportService::PDF_MAX_ROWS + 1) * 100
            && $data['transactions']->first()->date->gte($data['transactions']->last()->date));
    });

    it('points to Excel when rows were left out', function () {
        $user = User::factory()->create();
        $category = Category::factory()->expense()->system()->create();
        Transaction::factory()->for($user)->expense()->count(2)->create(['category_id' => $category->id]);

        $render = fn (int $totalCount) => view('pdf.transactions', [
            'transactions' => $user->transactions()->with('category')->get(),
            'totalCount' => $totalCount,
            'income' => 0,
            'expense' => 0,
            'savings' => 0,
            'balance' => 0,
            'currency' => 'RUB',
            'from' => null,
            'to' => null,
            'generatedAt' => now(),
        ])->render();

        expect($render(1500))->toContain(__('export.pdf_truncated', ['shown' => '2', 'total' => '1 500']))
            ->and($render(2))->not->toContain('Excel');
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
