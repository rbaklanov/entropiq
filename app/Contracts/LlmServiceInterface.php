<?php

namespace App\Contracts;

use App\Dto\AdvicePayload;
use App\Enums\AdviceSource;

interface LlmServiceInterface
{
    /**
     * @return array{title: string, body: string, source: AdviceSource}
     */
    public function generateAdviceText(AdvicePayload $payload): array;
}
