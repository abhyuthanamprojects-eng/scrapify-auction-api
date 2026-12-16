<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\Cache;

class TermsCondition extends Model
{
    public const ACTIVE_CACHE_KEY = 'terms_conditions:active';

    protected $guarded = [];

    protected $casts = [
        'is_active' => 'boolean',
        'is_default' => 'boolean',
        'sort_order' => 'integer',
    ];

    protected static function booted(): void
    {
        static::saved(fn () => Cache::forget(self::ACTIVE_CACHE_KEY));
        static::deleted(fn () => Cache::forget(self::ACTIVE_CACHE_KEY));
    }

    /** Cached active T&C rows ordered deterministically to avoid N+1 resource queries. */
    public static function cachedActive(): Collection
    {
        return Cache::remember(
            self::ACTIVE_CACHE_KEY,
            300,
            fn () => self::active()
                ->orderBy('sort_order')
                ->orderBy('id')
                ->get(['id', 'title', 'content', 'type', 'applicable_to', 'category_id', 'sort_order']),
        );
    }

    public function category(): BelongsTo
    {
        return $this->belongsTo(Category::class);
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function scopeActive($query)
    {
        return $query->where('is_active', true);
    }

    public function scopeForCategory($query, ?int $categoryId, ?int $subcategoryId = null)
    {
        return $query->where(function ($q) use ($categoryId, $subcategoryId) {
            $q->whereNull('category_id');
            $ids = array_filter([$categoryId, $subcategoryId]);
            if ($ids) {
                $q->orWhereIn('category_id', $ids);
            }
        });
    }

    public function scopeForRole($query, string $role)
    {
        return $query->whereIn('applicable_to', [$role, 'all']);
    }
}
