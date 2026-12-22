<?php

namespace App\Models;

use App\Enums\SubscriptionPlan;
use App\Enums\SubscriptionStatus;
use Database\Factories\SubscriptionFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * @property SubscriptionPlan $plan
 * @property int $price Price in cents the subscriber agreed to, charged on every renewal
 * @property SubscriptionStatus $status
 * @property Carbon $starts_at
 * @property ?Carbon $ends_at
 * @property bool $auto_renew
 * @property ?Carbon $renewal_reminder_sent_at
 * @property-read User $user
 */
class Subscription extends Model
{
    /** @use HasFactory<SubscriptionFactory> */
    use HasFactory;

    protected $fillable = [
        'user_id',
        'plan',
        'price',
        'status',
        'auto_renew',
        'starts_at',
        'ends_at',
        'renewal_reminder_sent_at',
    ];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'plan' => SubscriptionPlan::class,
            'price' => 'integer',
            'status' => SubscriptionStatus::class,
            'auto_renew' => 'boolean',
            'starts_at' => 'datetime',
            'ends_at' => 'datetime',
            'renewal_reminder_sent_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class)->withTrashed();
    }

    /** @return HasMany<Payment, $this> */
    public function payments(): HasMany
    {
        return $this->hasMany(Payment::class);
    }

    /** @param Builder<self> $query */
    public function scopeActive(Builder $query): void
    {
        $query->where('status', SubscriptionStatus::Active);
    }

    public function isActive(): bool
    {
        return $this->status === SubscriptionStatus::Active
            && ($this->ends_at === null || $this->ends_at->isFuture());
    }
}
