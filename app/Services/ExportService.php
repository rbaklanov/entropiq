<?php

namespace App\Services;

use App\Contracts\ExportServiceInterface;
use App\Enums\TransactionType;
use App\Exports\TransactionsExport;
use App\Models\Transaction;
use App\Models\User;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\File;
use Maatwebsite\Excel\Excel as ExcelType;
use Maatwebsite\Excel\Facades\Excel;
use RuntimeException;
use Symfony\Component\HttpFoundation\StreamedResponse;

class ExportService implements ExportServiceInterface
{
    /**
     * DomPDF memory grows with every row of the document (about 200 MB for 1 200 rows)
     * and the app container has 768 MB for everything, so the PDF lists only the
     * latest rows; the totals still cover the whole period and Excel has every row.
     */
    public const int PDF_MAX_ROWS = 1000;

    /** @param array<string, mixed> $filters */
    public function transactionsToCsv(User $user, array $filters = []): StreamedResponse
    {
        $transactions = $this->fetchTransactions($user, $filters);

        return response()->streamDownload(function () use ($transactions) {
            $handle = fopen('php://output', 'w');

            if ($handle === false) {
                throw new RuntimeException('Cannot open the output stream for the CSV export.');
            }

            fprintf($handle, chr(0xEF).chr(0xBB).chr(0xBF));

            fputcsv($handle, [
                __('export.date'),
                __('export.type'),
                __('export.category'),
                __('export.amount'),
                __('export.currency'),
                __('export.comment'),
            ], ';');

            foreach ($transactions as $transaction) {
                $categoryName = $transaction->category->localizedName();

                $type = $transaction->type === TransactionType::Income
                    ? __('export.income')
                    : __('export.expense');

                fputcsv($handle, [
                    $transaction->date->format('d.m.Y'),
                    $type,
                    $categoryName,
                    number_format($transaction->amount / 100, 2, ',', ''),
                    $transaction->currency_code,
                    $transaction->comment ?? '',
                ], ';');
            }

            fclose($handle);
        }, "transactions_{$user->id}.csv", [
            'Content-Type' => 'text/csv; charset=UTF-8',
        ]);
    }

    /** @param array<string, mixed> $filters */
    public function transactionsToPdf(User $user, array $filters = []): StreamedResponse
    {
        $transactions = $this->fetchTransactions($user, $filters);

        $income = $transactions->where('type', TransactionType::Income)->sum('amount');
        $savings = $transactions->filter(fn (Transaction $transaction) => $transaction->isSavingsTransfer())->sum('amount');
        $expense = $transactions->where('type', TransactionType::Expense)->sum('amount') - $savings;

        // DomPDF caches metrics of the bundled TTF fonts here; on production storage is a volume that predates the folder.
        File::ensureDirectoryExists(config('dompdf.options.font_cache', storage_path('fonts')));

        $pdf = Pdf::loadView('pdf.transactions', [
            'transactions' => $transactions->take(self::PDF_MAX_ROWS),
            'totalCount' => $transactions->count(),
            'income' => $income,
            'expense' => $expense,
            'savings' => $savings,
            'balance' => $income - $expense,
            'currency' => $user->currency_code,
            'from' => $filters['from'] ?? null,
            'to' => $filters['to'] ?? null,
            'generatedAt' => now(),
        ]);

        return response()->streamDownload(
            fn () => print ($pdf->output()),
            "transactions_{$user->id}.pdf",
            ['Content-Type' => 'application/pdf'],
        );
    }

    /** @param array<string, mixed> $filters */
    public function transactionsToExcel(User $user, array $filters = []): StreamedResponse
    {
        $content = Excel::raw(
            new TransactionsExport($this->fetchTransactions($user, $filters)),
            ExcelType::XLSX,
        );

        return response()->streamDownload(
            fn () => print ($content),
            "transactions_{$user->id}.xlsx",
            ['Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'],
        );
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return Collection<int, Transaction>
     */
    private function fetchTransactions(User $user, array $filters): Collection
    {
        $query = $user->transactions()->with('category')->orderBy('date', 'desc');

        if (isset($filters['from']) && $filters['from'] instanceof Carbon) {
            $query->where('date', '>=', $filters['from']);
        }

        if (isset($filters['to']) && $filters['to'] instanceof Carbon) {
            $query->where('date', '<=', $filters['to']);
        }

        return $query->get();
    }
}
