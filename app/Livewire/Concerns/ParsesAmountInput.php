<?php

namespace App\Livewire\Concerns;

/**
 * Keeps the amount typed by the user (rubles with an optional fraction) in step with the amount in cents.
 */
trait ParsesAmountInput
{
    public int $amount = 0;

    public string $amountDisplay = '';

    public function updatedAmountDisplay(string $value): void
    {
        $normalized = str_replace(',', '.', $value);
        $normalized = (string) preg_replace('/[^\d.]/', '', $normalized);

        $parts = explode('.', $normalized, 2);
        $integer = ltrim($parts[0], '0') ?: '';
        $decimal = isset($parts[1]) ? substr($parts[1], 0, 2) : null;

        $kopecks = ((int) $integer) * 100;
        if ($decimal !== null) {
            $kopecks += (int) str_pad($decimal, 2, '0');
        }

        $this->amount = $kopecks;

        if ($integer === '' && $decimal === null) {
            $this->amountDisplay = '';

            return;
        }

        $formatted = $integer !== '' ? number_format((int) $integer, 0, '', ' ') : '0';
        $this->amountDisplay = $decimal !== null
            ? "{$formatted}.{$decimal}"
            : $formatted;
    }

    private function formatAmount(int $kopecks): string
    {
        $rubles = intdiv($kopecks, 100);
        $cents = $kopecks % 100;

        $formatted = number_format($rubles, 0, '', ' ');

        if ($cents > 0) {
            return "{$formatted}.".str_pad((string) $cents, 2, '0', STR_PAD_LEFT);
        }

        return $formatted;
    }
}
