<?php

namespace App\Http\Controllers;

use App\Http\Resources\LanguageResource;
use App\Models\User;
use App\Policies\UserPolicy;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Orion\Http\Controllers\RelationController;

class UserLanguageController extends RelationController
{
    protected $model = User::class;

    protected $policy = UserPolicy::class;

    protected $relation = 'languages';

    protected $resource = LanguageResource::class;

    public function include(): array
    {
        return ['pivot'];
    }

    /**
     * Only the user themself (or an admin) may act on a user's languages.
     */
    protected function assertCanManageUser(Request $request, $parentKey): void
    {
        $authUser = $request->user();

        abort_unless(
            $authUser && ((string) $authUser->getKey() === (string) $parentKey || $authUser->hasRole('admin')),
            403
        );
    }

    /**
     * Every Orion relation operation (index/show/store/update/destroy/associate/dissociate/batch)
     * resolves the parent through this hook, so the ownership check applies to all of them.
     */
    protected function buildParentFetchQuery(Request $request, $parentKey): Builder
    {
        $this->assertCanManageUser($request, $parentKey);

        return parent::buildParentFetchQuery($request, $parentKey);
    }

    public function associate(Request $request, ...$args)
    {
        $this->assertCanManageUser($request, $args[0] ?? null);

        // Validate required parameters
        $request->validate([
            'related_key' => 'required|integer|exists:languages,id',
        ]);

        /** @var User $user */
        $user = User::findOrFail($args[0]);
        $newLanguageId = $request->input('related_key');

        // Check for existing association
        if ($user->languages()->where('languages.id', $newLanguageId)->exists()) {
            $userlanguage = new LanguageResource($user->languages()->first());

            // Return without changes if already associated
            return response()->json([
                'message' => __('language.already_associated'),
                'language' => $userlanguage->code,
            ], 200);
        }

        // Dissociate all existing languages
        $user->languages()->detach();

        // Associate the new language
        $user->languages()->attach($newLanguageId, [
            'is_preferred' => true, // Set the new language as preferred
        ]);

        // Return the newly associated language
        return response()->json([
            'message' => __('language.message'),
        ], 200);
    }
}
