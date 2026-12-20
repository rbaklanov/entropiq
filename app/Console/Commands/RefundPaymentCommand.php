<?php

namespace App\Console\Commands;

use App\Actions\RefundPayment;
use App\Exceptions\PaymentGatewayException;
use App\Models\Payment;
use App\Support\Money;
use Illuminate\Console\Command;
use InvalidArgumentException;

class RefundPaymentCommand extends Command
{
    protected $signature = 'payments:refund
                            {payment : Payment ID (the Robokassa invoice number)}
                            {--amount= : Amount in rubles, by default the amount due under the offer}
                            {--force : Skip the confirmation}';

    protected $description = 'Request a refund through the payment provider, Premium ends once the refund is done';

    public function handle(RefundPayment $refund): int
    {
        $payment = Payment::find($this->argument('payment'));

        if ($payment === null) {
            $this->error('Payment not found.');

            return self::FAILURE;
        }

        $amountOption = $this->option('amount');
        $amount = is_string($amountOption) && $amountOption !== ''
            ? (int) round((float) str_replace(',', '.', $amountOption) * 100)
            : $refund->refundableAmount($payment);

        $this->info("Payment #{$payment->id}: paid ".Money::amount($payment->amount).' ₽ on '.$payment->paid_at?->format('d.m.Y').', refund '.Money::amount($amount).' ₽.');

        if (! $this->option('force') && ! $this->confirm('Refund this amount? Premium ends once the provider finishes the refund.')) {
            $this->comment('Cancelled.');

            return self::SUCCESS;
        }

        try {
            $payment = $refund->execute($payment, $amount);
        } catch (InvalidArgumentException|PaymentGatewayException $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        }

        $this->comment("Refund requested, provider request id {$payment->refund_request_id}. Auto renewal is off.");
        $this->comment('Premium ends when the provider finishes the refund, payments:sync-refunds checks it every 10 minutes.');

        if ($amount < $payment->amount) {
            $kept = Money::amount($payment->amount - $amount);

            $this->warn("Robochecks cancel the whole receipt in Moy nalog on any refund. Issue a new receipt for the kept {$kept} ₽ there by hand.");
        }

        return self::SUCCESS;
    }
}
