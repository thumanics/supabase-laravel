<?php

namespace App\Http\Controllers;

use App\Http\Resources\CountryResource;
use App\Models\User;
use App\Policies\UserPolicy;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Orion\Http\Controllers\RelationController;

class UserCountryController extends RelationController
{
    protected $model = User::class;

    protected $policy = UserPolicy::class;

    protected $relation = 'country';

    protected $resource = CountryResource::class;

    /**
     * Every Orion relation operation (index/show/store/update/destroy/associate/dissociate)
     * resolves the parent through this hook: only the user themself or an admin may act
     * on a user's country.
     */
    protected function buildParentFetchQuery(Request $request, $parentKey): Builder
    {
        $authUser = $request->user();

        abort_unless(
            $authUser && ((string) $authUser->getKey() === (string) $parentKey || $authUser->hasRole('admin')),
            403
        );

        return parent::buildParentFetchQuery($request, $parentKey);
    }
}
