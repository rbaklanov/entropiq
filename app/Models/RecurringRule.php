<?php

namespace App\Models;

use App\Enums\RecurringInterval;
use App\Enums\TransactionType;
use Database\Factories\RecurringRuleFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * @property TransactionType $type
 * @property RecurringInterval $interval
 * @property ?int $anchor_day
 * @property Carbon $next_run_at
 */
class RecurringRule extends Model
{
    /** @use HasFactory<RecurringRuleFactory> */
    use HasFactory;

    protected $fillable = [
        'user_id',
        'type',
        'amount',
        'category_id',
        'currency_code',
        'comment',
        'interval',
        'anchor_day',
        'next_run_at',
        'is_active',
    ];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'type' => TransactionType::class,
            'amount' => 'integer',
            'interval' => RecurringInterval::class,
            'anchor_day' => 'integer',
            'next_run_at' => 'datetime',
            'is_active' => 'boolean',
        ];
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** @return BelongsTo<Category, $this> */
    public function category(): BelongsTo
    {
        return $this->belongsTo(Category::class);
    }

    /** @param Builder<self> $query */
    public function scopeActive(Builder $query): void
    {
        $query->where('is_active', true);
    }

    /** @param Builder<self> $query */
    public function scopeDue(Builder $query, ?Carbon $now = null): void
    {
        $query->active()->where('next_run_at', '<=', $now ?? now());
    }

    /** @return HasMany<Transaction, $this> */
    public function transactions(): HasMany
    {
        return $this->hasMany(Transaction::class);
    }

    /**
     * Monthly and yearly rules return to the day they were started on, so a rule from the 31st
     * runs on the last day of shorter months and comes back to the 31st afterwards.
     */
    public function calculateNextRunAt(): Carbon
    {
        $current = $this->next_run_at->copy();

        if ($this->interval === RecurringInterval::Daily) {
            return $current->addDay();
        }

        if ($this->interval === RecurringInterval::Weekly) {
            return $current->addWeek();
        }

        $next = $this->interval === RecurringInterval::Monthly
            ? $current->addMonthNoOverflow()
            : $current->addYearNoOverflow();

        $anchorDay = $this->anchor_day ?? $this->next_run_at->day;

        return $next->day(min($anchorDay, $next->daysInMonth));
    }
}
