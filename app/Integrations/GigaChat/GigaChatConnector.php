<?php

namespace App\Integrations\GigaChat;

use Saloon\Contracts\Authenticator;
use Saloon\Http\Auth\TokenAuthenticator;
use Saloon\Http\Connector;
use Saloon\Traits\Plugins\AcceptsJson;
use Saloon\Traits\Plugins\HasTimeout;

class GigaChatConnector extends Connector
{
    use AcceptsJson;
    use HasTimeout;
    use RetriesServerErrors;

    public ?int $tries = 2;

    public ?int $retryInterval = 2000;

    public ?bool $throwOnMaxTries = false;

    protected float $connectTimeout = 10.0;

    protected float $requestTimeout = 30.0;

    public function __construct(
        public readonly string $accessToken,
        public readonly bool|string $verifySsl = true,
        ?float $timeout = null,
        public readonly string $baseUrl = 'https://api.giga.chat/v1',
    ) {
        if ($timeout !== null) {
            $this->requestTimeout = $timeout;
        }
    }

    public function resolveBaseUrl(): string
    {
        return rtrim($this->baseUrl, '/');
    }

    protected function defaultAuth(): ?Authenticator
    {
        return new TokenAuthenticator($this->accessToken);
    }

    /**
     * @return array<string, mixed>
     */
    protected function defaultConfig(): array
    {
        return [
            'verify' => $this->verifySsl,
        ];
    }
}
