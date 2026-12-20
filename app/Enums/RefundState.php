<?php

namespace App\Enums;

/**
 * Refund request states from the Robokassa Refund API (Refund/GetState, field "label").
 */
enum RefundState: string
{
    case Processing = 'processing';
    case Finished = 'finished';
    case Canceled = 'canceled';
}
