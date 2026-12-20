<?php

namespace App\Services;

use App\Contracts\AiAdviceServiceInterface;
use App\Contracts\LlmServiceInterface;
use App\Models\AiAdvice;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

class AiAdviceService implements AiAdviceServiceInterface
{
    /** A rule is muted for a user when this many of their latest ratings for it are negative. */
    public const int MUTE_AFTER_DISLIKES = 2;

    /** A muted rule produces at most one advice per this many days instead of one per day. */
    public const int MUTED_RULE_COOLDOWN_DAYS = 14;

    public function __construct(
        private readonly AiAdviceRuleEngine $ruleEngine,
        private readonly LlmServiceInterface $llmService,
    ) {}

    /**
     * @return Collection<int, AiAdvice>
     */
    public function generateForUser(User $user): Collection
    {
        $payloads = $this->ruleEngine->evaluate($user);

        if (empty($payloads)) {
            return collect();
        }

        $advices = collect();

        foreach ($payloads as $payload) {
            if ($this->alreadyGeneratedToday($user, $payload->ruleKey)) {
                continue;
            }

            if ($this->isRuleMuted($user, $payload->ruleKey) && $this->generatedWithinCooldown($user, $payload->ruleKey)) {
                continue;
            }

            $text = $this->llmService->generateAdviceText($payload);

            $advice = AiAdvice::create([
                'user_id' => $user->id,
                'title' => $text['title'],
                'body' => $text['body'],
                'basis_data' => $payload->basisData,
                'source' => $text['source'],
                'is_read' => false,
                'generated_at' => Carbon::now(),
            ]);

            $advices->push($advice);
        }

        return $advices;
    }

    private function alreadyGeneratedToday(User $user, string $ruleKey): bool
    {
        return AiAdvice::where('user_id', $user->id)
            ->where('generated_at', '>=', Carbon::today())
            ->forRule($ruleKey)
            ->exists();
    }

    /**
     * The user's latest ratings for this rule are all negative. A later positive rating lifts the mute.
     */
    public function isRuleMuted(User $user, string $ruleKey): bool
    {
        return $this->mutes($this->latestRated($user->id, $ruleKey));
    }

    public function isMutedBy(AiAdvice $advice): bool
    {
        $ruleKey = $advice->basis_data['rule'] ?? null;

        if (! is_string($ruleKey)) {
            return false;
        }

        if ($advice->rating !== AiAdvice::RATING_UNHELPFUL) {
            return false;
        }

        $latestRated = $this->latestRated($advice->user_id, $ruleKey);

        return $this->mutes($latestRated) && $latestRated->contains('id', $advice->id);
    }

    /** @return Collection<int, AiAdvice> */
    private function latestRated(int $userId, string $ruleKey): Collection
    {
        return AiAdvice::where('user_id', $userId)
            ->forRule($ruleKey)
            ->rated()
            ->latest('generated_at')
            ->limit(self::MUTE_AFTER_DISLIKES)
            ->get(['id', 'rating']);
    }

    /** @param  Collection<int, AiAdvice>  $latestRated */
    private function mutes(Collection $latestRated): bool
    {
        return $latestRated->count() === self::MUTE_AFTER_DISLIKES
            && $latestRated->every(fn (AiAdvice $advice) => $advice->rating === AiAdvice::RATING_UNHELPFUL);
    }

    private function generatedWithinCooldown(User $user, string $ruleKey): bool
    {
        return AiAdvice::where('user_id', $user->id)
            ->where('generated_at', '>=', Carbon::today()->subDays(self::MUTED_RULE_COOLDOWN_DAYS - 1))
            ->forRule($ruleKey)
            ->exists();
    }
}
