<?php

namespace App\Console\Commands;

use App\Contracts\AdminAlertServiceInterface;
use App\Contracts\AiAdviceServiceInterface;
use App\Enums\AdviceSource;
use App\Mail\AdviceTemplatesAlertMail;
use App\Models\AiAdvice;
use App\Models\User;
use Illuminate\Console\Command;

class AdviceGenerateCommand extends Command
{
    protected $signature = 'advice:generate
                            {--user= : Generate for a specific user ID}';

    protected $description = 'Generate AI advice for users based on financial analysis rules';

    private const ALERT_THROTTLE_KEY = 'advice-templates';

    private const ALERT_THROTTLE_HOURS = 24;

    public function handle(AiAdviceServiceInterface $adviceService, AdminAlertServiceInterface $alerts): int
    {
        $query = User::query();

        if ($userId = $this->option('user')) {
            $query->where('id', $userId);
        }

        $users = $query->get();
        $totalAdvices = 0;

        $this->info("Processing {$users->count()} user(s)...");

        foreach ($users as $user) {
            $this->info("Generating advice for user #{$user->id}...");

            $advices = $adviceService->generateForUser($user);
            $totalAdvices += $advices->count();

            foreach ($advices as $advice) {
                $this->line("  — {$advice->title}");
            }

            if ($advices->isEmpty()) {
                $this->line('  — no new advice (no rule triggered, or already advised today, or muted)');
            }
        }

        $this->comment("Generated {$totalAdvices} advice(s) for {$users->count()} user(s).");

        if ($this->option('user') === null) {
            $this->checkTemplateShare($alerts);
        }

        return self::SUCCESS;
    }

    /**
     * GigaChat failures fall back to templates silently, so a day dominated by
     * templates is the only visible sign that the model stopped working.
     */
    private function checkTemplateShare(AdminAlertServiceInterface $alerts): void
    {
        if (config('services.llm.driver') !== 'gigachat') {
            return;
        }

        $since = now()->subDay();

        $recentWithSource = AiAdvice::query()
            ->where('generated_at', '>=', $since)
            ->whereNotNull('source');

        $total = (clone $recentWithSource)->count();
        $templates = (clone $recentWithSource)->where('source', AdviceSource::Template)->count();

        if ($templates * 2 <= $total) {
            return;
        }

        $this->warn("Templates made {$templates} of {$total} advice(s) in the last day.");

        $alerts->send(
            new AdviceTemplatesAlertMail($templates, $total, $since, now()),
            self::ALERT_THROTTLE_KEY,
            self::ALERT_THROTTLE_HOURS,
        );
    }
}
