<?php

namespace App\Console\Commands;

use App\Actions\SyncRefundState;
use App\Enums\PaymentStatus;
use App\Exceptions\PaymentGatewayException;
use App\Models\Payment;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

class SyncRefundsCommand extends Command
{
    protected $signature = 'payments:sync-refunds';

    protected $description = 'Check pending refund requests at the payment provider and end Premium once a refund is done';

    public function handle(SyncRefundState $syncRefundState): int
    {
        $payments = Payment::query()
            ->where('status', PaymentStatus::RefundPending)
            ->orderBy('id')
            ->get();

        $failed = 0;

        foreach ($payments as $payment) {
            $this->info("Checking refund for payment #{$payment->id}...");

            try {
                $state = $syncRefundState->execute($payment);
            } catch (PaymentGatewayException $exception) {
                $failed++;
                $this->error($exception->getMessage());
                Log::warning('Refund state check failed', ['payment_id' => $payment->id, 'message' => $exception->getMessage()]);

                continue;
            }

            $this->line("  {$state->value}");
        }

        $this->comment("Checked {$payments->count()} pending refunds, {$failed} failed.");

        return $failed > 0 ? self::FAILURE : self::SUCCESS;
    }
}
