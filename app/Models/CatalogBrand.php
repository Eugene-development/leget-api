<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable(['category_id', 'slug', 'value', 'description', 'full_description', 'logo', 'is_active', 'sort_order'])]
class CatalogBrand extends Model
{
    use HasUlids;

    protected function casts(): array
    {
        return ['is_active' => 'boolean', 'sort_order' => 'integer'];
    }

    public function scopeVisibleOnSite(Builder $query, License $license): Builder
    {
        return $query->where('is_active', true)
            ->where(fn ($q) => $q->whereNull('license_id')->orWhere('license_id', $license->id));
    }

    public function category(): BelongsTo
    {
        return $this->belongsTo(Category::class);
    }
}
