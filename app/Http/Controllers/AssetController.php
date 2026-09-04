<?php

namespace App\Http\Controllers;

use App\Http\Requests\AssetRequest;
use App\Http\Resources\AssetResource;
use App\Http\Resources\Collections\AssetCollection;
use App\Models\Asset;
use App\Models\Portfolio;
use App\Policies\AssetPolicy;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Orion\Http\Controllers\Controller;
use Orion\Http\Requests\Request;

/**
 * CRUD over the physical assets of a portfolio.
 *
 * Reads are open to any authenticated account (AssetPolicy), writes are
 * reserved to administrators.
 *
 * No `withCount` is declared: an asset has no countable relation yet. The
 * measurements of lot 2 will add one.
 */
class AssetController extends Controller
{
    protected $model = Asset::class;

    protected $policy = AssetPolicy::class;

    protected $resource = AssetResource::class;

    protected $collectionResource = AssetCollection::class;

    protected $request = AssetRequest::class;

    public function limit(): int
    {
        return config('app.limit_pagination');
    }

    public function maxLimit(): int
    {
        return config('app.max_pagination');
    }

    /**
     * @return array<int, string>
     */
    public function searchableBy(): array
    {
        return ['name', 'slug', 'reference', 'operator', 'site'];
    }

    /**
     * @return array<int, string>
     */
    public function sortableBy(): array
    {
        return ['name', 'status', 'type', 'commissioned_at', 'created_at'];
    }

    /**
     * @return array<int, string>
     */
    public function filterableBy(): array
    {
        return ['id', 'portfolio_id', 'type', 'status', 'country_id', 'operator', 'commissioned_at'];
    }

    /**
     * @return array<int, string>
     */
    public function includes(): array
    {
        return ['portfolio', 'country', 'creator'];
    }

    /**
     * AssetResource resolves the currency of an asset that carries none from
     * its portfolio, so the parent is always eager loaded — otherwise every
     * listing would fire one query per row. A caller that explicitly included
     * `portfolio` gets the full record and is left alone.
     *
     * @param  array<int, string>  $requestedRelations
     */
    protected function buildFetchQuery(Request $request, array $requestedRelations): Builder
    {
        return $this->withParentPortfolio(
            parent::buildFetchQuery($request, $requestedRelations),
            $requestedRelations
        );
    }

    /**
     * Orion routes the listing through `buildIndexFetchQuery`; it delegates to
     * `buildFetchQuery`, but the eager load is repeated here on purpose. Relying
     * on that delegation alone let the resource lazy-load the parent instead —
     * one query per row, and a payload where `portfolio` appeared only on the
     * rows that happened to inherit a value, which is exactly the inconsistency
     * the UI showed.
     *
     * @param  array<int, string>  $requestedRelations
     */
    protected function buildIndexFetchQuery(Request $request, array $requestedRelations): Builder
    {
        return $this->withParentPortfolio(
            parent::buildIndexFetchQuery($request, $requestedRelations),
            $requestedRelations
        );
    }

    /**
     * Carries the parent's name, slug and currency as scalar columns.
     *
     * An eager load does NOT survive here: Orion's RelationsResolver strips
     * every loaded relation the caller did not ask for
     * (`guardRelationsForCollection`), right before serialisation. The resource
     * then touched `$asset->portfolio` to resolve an inherited currency, which
     * lazy-loaded the parent one row at a time and made `portfolio` appear only
     * on the rows that inherited something.
     *
     * Sub-selects are computed in the same query, are invisible to the relation
     * guard, and give every row the same shape.
     *
     * @param  array<int, string>  $requestedRelations
     */
    private function withParentPortfolio(Builder $query, array $requestedRelations): Builder
    {
        $parent = fn (string $column) => Portfolio::query()
            ->select($column)
            ->whereColumn('portfolios.id', 'assets.portfolio_id')
            ->limit(1);

        $query->addSelect([
            'assets.*',
            'portfolio_name' => $parent('name'),
            'portfolio_slug' => $parent('slug'),
            'portfolio_currency' => $parent('currency'),
        ]);

        // A caller that explicitly included `portfolio` also gets the relation.
        if (in_array('portfolio', $requestedRelations, true)) {
            $query->with('portfolio');
        }

        return $query;
    }

    /**
     * `created_by` is not fillable: it is stamped here from the authenticated
     * user, never taken from the payload.
     */
    protected function beforeStore(Request $request, Model $entity)
    {
        $entity->created_by = $request->user()?->id;

        return null;
    }
}
