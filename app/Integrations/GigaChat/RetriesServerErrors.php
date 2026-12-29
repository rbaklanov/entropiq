<?php

namespace App\Integrations\GigaChat;

use Saloon\Exceptions\Request\FatalRequestException;
use Saloon\Exceptions\Request\RequestException;
use Saloon\Http\Request;

/**
 * Retries only after a connection error or a 5xx answer. Client errors
 * (401, 402, 429) are not retried: another try gets the same answer.
 * The connector sets $tries, $retryInterval and $throwOnMaxTries itself,
 * because Saloon already declares them on Connector.
 */
trait RetriesServerErrors
{
    public function handleRetry(FatalRequestException|RequestException $exception, Request $request): bool
    {
        if ($exception instanceof FatalRequestException) {
            return true;
        }

        return $exception->getResponse()->serverError();
    }
}
