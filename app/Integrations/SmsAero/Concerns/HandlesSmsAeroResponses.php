<?php

namespace App\Integrations\SmsAero\Concerns;

use App\Support\PhoneNumbers;
use Exception;
use Illuminate\Support\Facades\Log;
use JsonException;
use Saloon\Http\Response;

trait HandlesSmsAeroResponses
{
    private function wasAccepted(Response $response): bool
    {
        if (! $response->successful()) {
            return false;
        }

        try {
            return $response->json('success') === true;
        } catch (JsonException) {
            return false;
        }
    }

    private function logFailure(string $message, string $phone, ?Response $response = null, ?Exception $exception = null): void
    {
        $providerMessage = null;

        if ($response instanceof Response) {
            try {
                $value = $response->json('message');
                $providerMessage = is_string($value) ? $value : null;
            } catch (JsonException) {
                $providerMessage = null;
            }
        }

        $context = [
            'phone' => PhoneNumbers::mask($phone),
            'http_status' => $response?->status(),
            'provider_message' => $providerMessage === null ? null : $this->withoutPersonalData($providerMessage, $phone),
        ];

        if ($exception instanceof Exception) {
            $context['exception_class'] = $exception::class;
            $context['exception_message'] = $this->withoutPersonalData($exception->getMessage(), $phone);
        }

        Log::warning($message, $context);
    }

    /** Guzzle adds the request URL to connection errors, and the Telegram request carries the phone and the code in its query. */
    private function withoutPersonalData(string $text, string $phone): string
    {
        $withoutQuery = (string) preg_replace('~(https?://[^\s?]+)\?\S*~i', '$1?***', $text);

        return str_replace($phone, PhoneNumbers::mask($phone), $withoutQuery);
    }
}
