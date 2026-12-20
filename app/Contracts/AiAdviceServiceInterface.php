<?php

namespace App\Contracts;

use App\Models\AiAdvice;
use App\Models\User;
use Illuminate\Support\Collection;

interface AiAdviceServiceInterface
{
    /**
     * @return Collection<int, AiAdvice>
     */
    public function generateForUser(User $user): Collection;

    public function isRuleMuted(User $user, string $ruleKey): bool;

    /**
     * The advice is one of the unhelpful ratings that currently mute its rule,
     * so rating it helpful lifts the mute.
     */
    public function isMutedBy(AiAdvice $advice): bool;
}
