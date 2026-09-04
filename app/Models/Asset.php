<?php

namespace App\Models;

use Database\Factories\AssetFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;
use Spatie\Sluggable\HasSlug;
use Spatie\Sluggable\SlugOptions;

/**
 * A physical asset financed by a portfolio.
 *
 * `type` and `status` are free strings validated against config/assets.php at
 * the request layer, so a new technology is a config change. `capacity_unit`
 * and `currency` are nullable and mean "inherit": the unit defaults to the one
 * the type is naturally expressed in, the currency to the portfolio's.
 */
class Asset extends Model
{
    /** @use HasFactory<AssetFactory> */
    use HasFactory, HasSlug, SoftDeletes;

    /**
     * `created_by` is deliberately NOT mass assignable: it is set by
     * AssetController::beforeStore from the authenticated user.
     *
     * @var list<string>
     */
    protected $fillable = [
        'portfolio_id',
        'name',
        'slug',
        'reference',
        'type',
        'status',
        'operator',
        'country_id',
        'site',
        'latitude',
        'longitude',
        'capacity_value',
        'capacity_unit',
        'commissioned_at',
        'expected_annual_production',
        'expected_annual_revenue',
        'currency',
        'notes',
    ];

    protected $attributes = [
        'status' => 'planned',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'portfolio_id' => 'integer',
            'country_id' => 'integer',
            'created_by' => 'integer',
            'commissioned_at' => 'date',
        ];
    }

    public function getSlugOptions(): SlugOptions
    {
        return SlugOptions::create()
            ->generateSlugsFrom('name')
            ->saveSlugsTo('slug')
            ->doNotGenerateSlugsOnUpdate();
    }

    /**
     * @return BelongsTo<Portfolio, $this>
     */
    public function portfolio(): BelongsTo
    {
        return $this->belongsTo(Portfolio::class);
    }

    /**
     * @return BelongsTo<Country, $this>
     */
    public function country(): BelongsTo
    {
        return $this->belongsTo(Country::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /**
     * Assets that are expected to report measurements. The other statuses are
     * reported on but not measured, which keeps the dashboards from raising
     * false "missing data" alerts.
     *
     * @param  Builder<Asset>  $query
     * @return Builder<Asset>
     */
    public function scopeOperational(Builder $query): Builder
    {
        return $query->whereIn('status', (array) config('assets.measuring_statuses', []));
    }

    /**
     * @param  Builder<Asset>  $query
     * @return Builder<Asset>
     */
    public function scopeOfType(Builder $query, string $type): Builder
    {
        return $query->where('type', $type);
    }

    /**
     * @param  Builder<Asset>  $query
     * @return Builder<Asset>
     */
    public function scopeForPortfolio(Builder $query, int|string $portfolioId): Builder
    {
        return $query->where('portfolio_id', $portfolioId);
    }

    /**
     * The currency this asset reports in: its own, or the portfolio's.
     */
    public function resolvedCurrency(): ?string
    {
        if ($this->currency) {
            return $this->currency;
        }

        // `portfolio_currency` is a sub-select added by AssetController: reading
        // it avoids touching the relation, which Orion strips before
        // serialisation and which would otherwise lazy-load once per row.
        $fromQuery = $this->getAttribute('portfolio_currency');

        if (is_string($fromQuery) && $fromQuery !== '') {
            return $fromQuery;
        }

        return $this->portfolio?->currency;
    }

    /**
     * The unit its capacity is expressed in: its own, or the default unit of
     * its type as declared in config/assets.php.
     */
    public function resolvedCapacityUnit(): ?string
    {
        if (filled($this->capacity_unit)) {
            return $this->capacity_unit;
        }

        $types = (array) config('assets.types', []);

        return $types[$this->type]['capacity_unit'] ?? null;
    }
}
