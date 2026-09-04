<?php

namespace App\Models;

use Database\Factories\PortfolioFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Spatie\Sluggable\HasSlug;
use Spatie\Sluggable\SlugOptions;

/**
 * A group of physical assets financed by the same fund.
 *
 * `currency` is the portfolio's reporting currency: an asset that carries none
 * of its own reports in this one (see Asset::resolvedCurrency()).
 */
class Portfolio extends Model
{
    /** @use HasFactory<PortfolioFactory> */
    use HasFactory, HasSlug, SoftDeletes;

    /**
     * `created_by` is deliberately NOT mass assignable: it is set by
     * PortfolioController::beforeStore from the authenticated user, never from
     * the request payload.
     *
     * @var list<string>
     */
    protected $fillable = [
        'name',
        'slug',
        'description',
        'manager',
        'currency',
        'is_active',
    ];

    protected $attributes = [
        'currency' => 'XOF',
        'is_active' => true,
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'is_active' => 'boolean',
            'created_by' => 'integer',
        ];
    }

    /**
     * Deleting a portfolio takes its assets with it. The database already
     * cascades a hard delete (assets.portfolio_id is ON DELETE CASCADE); a soft
     * delete has to be propagated by hand, otherwise the assets stay visible
     * and orphaned. Restoring is NOT cascaded: an asset deleted on its own
     * before the portfolio was must stay deleted.
     */
    protected static function booted(): void
    {
        static::deleting(function (self $portfolio): void {
            if ($portfolio->isForceDeleting()) {
                return;
            }

            $portfolio->assets()->get()->each->delete();
        });
    }

    public function getSlugOptions(): SlugOptions
    {
        return SlugOptions::create()
            ->generateSlugsFrom('name')
            ->saveSlugsTo('slug')
            ->doNotGenerateSlugsOnUpdate();
    }

    /**
     * @return HasMany<Asset, $this>
     */
    public function assets(): HasMany
    {
        return $this->hasMany(Asset::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /**
     * @param  Builder<Portfolio>  $query
     * @return Builder<Portfolio>
     */
    public function scopeActive(Builder $query): Builder
    {
        return $query->where('is_active', true);
    }
}
