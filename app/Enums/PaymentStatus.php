<?php

namespace App\Enums;

enum PaymentStatus: string
{
    case Pending = 'pending';
    case Completed = 'completed';
    case Failed = 'failed';
    case Refunded = 'refunded';

    /** A refund request is created at the provider and is not finished yet. */
    case RefundPending = 'refund_pending';

    public function isRefund(): bool
    {
        return $this === self::Refunded || $this === self::RefundPending;
    }
}
