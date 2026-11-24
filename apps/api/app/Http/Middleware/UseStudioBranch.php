<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Branches\BranchConnection;
use App\Branches\BranchManager;
use App\Models\User;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * `X-Branch: <name>` on the Studio routes that carry this middleware (SQL
 * editor, schema designer, row policies): the request works on that database
 * branch instead of the main database.
 *
 * - Only for an administrator signed in with a session: any request that
 *   carries a bearer token (personal access token, OAuth, mobile token) is
 *   refused, whatever the token allows.
 * - Only a ready, unexpired branch of the installation or project being
 *   served: the branch of another project does not exist here.
 * - The header means nothing anywhere else: the Data API, the accounts and
 *   every other route keep reading the main database.
 *
 * On a branch the three editors may write (config branches.allow_writes)
 * whatever the switches of the main database say; they are put back once
 * the request is answered.
 */
class UseStudioBranch
{
    public const HEADER = 'X-Branch';

    private const SWITCHES = ['studio.sql.allow_writes', 'studio.schema.allow_writes', 'studio.policies.allow_writes'];

    public function __construct(
        private readonly BranchManager $branches,
        private readonly BranchConnection $connection,
    ) {}

    public function handle(Request $request, Closure $next): Response
    {
        $name = $request->headers->get(self::HEADER);

        if ($name === null || $name === '') {
            return $next($request);
        }

        $user = $request->user();

        if ($request->bearerToken() !== null || $request->attributes->has(EnforceAccessToken::ATTRIBUTE)
            || ! $user instanceof User || ! $user->hasRole('admin')) {
            return new JsonResponse(['message' => __('studio.branch_forbidden'), 'code' => 'branch_forbidden'], 403);
        }

        $branch = $this->branches->usable($name);

        if ($branch === null) {
            return new JsonResponse(['message' => __('studio.branch_not_found'), 'code' => 'branch_not_found'], 404);
        }

        $switches = [];

        foreach (self::SWITCHES as $key) {
            $switches[$key] = config($key);
        }

        $this->connection->activate($branch);

        if ((bool) config('branches.allow_writes', true)) {
            config(array_fill_keys(self::SWITCHES, true));
        }

        try {
            $response = $next($request);
            $response->headers->set(self::HEADER, $branch->name);

            return $response;
        } finally {
            config($switches);
            $this->connection->deactivate();
        }
    }
}
