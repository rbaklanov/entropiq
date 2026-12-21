<?php

namespace App\Models;

use App\Enums\TransactionType;
use Database\Factories\CategoryFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Collection;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Exists;

/**
 * @property array<string, string> $name
 * @property TransactionType $type
 * @property bool $is_savings
 * @property ?int $parent_id
 */
class Category extends Model
{
    /** @use HasFactory<CategoryFactory> */
    use HasFactory;

    protected $fillable = [
        'name',
        'type',
        'icon',
        'is_system',
        'is_savings',
        'user_id',
        'parent_id',
        'sort_order',
    ];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'name' => 'json',
            'type' => TransactionType::class,
            'is_system' => 'boolean',
            'is_savings' => 'boolean',
        ];
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** @return BelongsTo<self, $this> */
    public function parent(): BelongsTo
    {
        return $this->belongsTo(self::class, 'parent_id');
    }

    /** @return HasMany<self, $this> */
    public function children(): HasMany
    {
        return $this->hasMany(self::class, 'parent_id');
    }

    /** @return HasMany<Transaction, $this> */
    public function transactions(): HasMany
    {
        return $this->hasMany(Transaction::class);
    }

    public function localizedName(): string
    {
        $locale = app()->getLocale();

        return $this->name[$locale] ?? $this->name['ru'] ?? '';
    }

    /** @param Builder<self> $query */
    public function scopeSystem(Builder $query): void
    {
        $query->where('is_system', true);
    }

    /**
     * Money moved to savings is kept, not spent: such categories stay out of
     * personal inflation and do not reduce the balance that inflation erodes.
     *
     * @param  Builder<self>  $query
     */
    public function scopeSavings(Builder $query): void
    {
        $query->where('is_savings', true);
    }

    /** @param Builder<self> $query */
    public function scopeForUser(Builder $query, int $userId): void
    {
        $query->where(function (Builder $q) use ($userId) {
            $q->where('is_system', true)
                ->orWhere('user_id', $userId);
        });
    }

    /** @param Builder<self> $query */
    public function scopeOwnedBy(Builder $query, int $userId): void
    {
        $query->where('user_id', $userId)->where('is_system', false);
    }

    /**
     * A user's own category always sits inside a system one and is priced by
     * its CPI groups, so inflation, savings and advice treat both the same.
     */
    public function rateCategoryId(): int
    {
        return $this->parent_id ?? $this->id;
    }

    /**
     * @param  array<int, int>  $categoryIds
     * @return array<int, int>
     */
    public static function rateCategoryIds(array $categoryIds): array
    {
        return self::whereIn('id', $categoryIds)
            ->get(['id', 'parent_id'])
            ->mapWithKeys(fn (self $category) => [$category->id => $category->rateCategoryId()])
            ->all();
    }

    public static function systemParentRule(string $type): Exists
    {
        return Rule::exists('categories', 'id')->where('is_system', true)->where('type', $type);
    }

    public static function availableRule(?int $userId, ?string $type = null): Exists
    {
        return Rule::exists('categories', 'id')
            ->when($type !== null, fn (Exists $rule) => $rule->where('type', $type))
            ->where(fn ($query) => $query->where('is_system', true)->orWhere('user_id', $userId));
    }

    /**
     * System categories in their order, each followed by the user's own
     * categories inside it, sorted by name.
     *
     * @return Collection<int, self>
     */
    public static function forPicker(?int $userId, ?string $type = null): Collection
    {
        $categories = self::forUser((int) $userId)
            ->when($type !== null && $type !== '', fn (Builder $query) => $query->where('type', $type))
            ->orderBy('sort_order')
            ->orderBy('id')
            ->get();

        $ownByParent = $categories
            ->reject(fn (self $category) => $category->is_system)
            ->sortBy(fn (self $category) => mb_strtolower($category->localizedName()))
            ->groupBy('parent_id');

        return $categories
            ->filter(fn (self $category) => $category->is_system)
            ->flatMap(fn (self $category) => collect([$category])->concat($ownByParent->get($category->id, [])))
            ->values()
            ->toBase();
    }
}
