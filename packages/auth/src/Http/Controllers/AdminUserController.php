<?php

declare(strict_types=1);

namespace SupabaseLaravel\Auth\Http\Controllers;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use SupabaseLaravel\Auth\Exceptions\AdminUserException;
use SupabaseLaravel\Auth\Http\Requests\AdminCreateUserRequest;
use SupabaseLaravel\Auth\Http\Requests\AdminDeleteUserRequest;
use SupabaseLaravel\Auth\Http\Requests\AdminListUsersRequest;
use SupabaseLaravel\Auth\Http\Requests\AdminUpdateUserRequest;
use SupabaseLaravel\Auth\Models\MfaFactor;
use SupabaseLaravel\Auth\Services\AdminUserService;
use SupabaseLaravel\Auth\Support\UserRepresentation;

/**
 * The GoTrue admin users API (supabase-js `auth.admin`):
 *   GET    /auth/v1/admin/users?page&per_page  {users, aud} + Link, X-Total-Count
 *   POST   /auth/v1/admin/users                createUser
 *   GET    /auth/v1/admin/users/{id}           getUserById
 *   PUT    /auth/v1/admin/users/{id}           updateUserById
 *   DELETE /auth/v1/admin/users/{id}           deleteUser {should_soft_delete}
 * Every user is the GoTrue user object (UserRepresentation) with its factors.
 */
class AdminUserController extends Controller
{
    public function __construct(private readonly AdminUserService $users) {}

    public function index(AdminListUsersRequest $request): JsonResponse
    {
        $page = $request->page();
        $perPage = $request->perPage();

        try {
            $result = $this->users->page($page, $perPage, $request->filter());
        } catch (AdminUserException $e) {
            return $this->refusal($e);
        }

        $factors = MfaFactor::query()
            ->whereIn('user_id', array_map(static fn (Authenticatable $user): mixed => $user->getAuthIdentifier(), $result['users']))
            ->orderBy('created_at')
            ->get()
            ->groupBy('user_id');

        $users = array_map(
            static fn (Authenticatable $user): array => UserRepresentation::withFactors($user, $factors->get($user->getAuthIdentifier(), collect())),
            $result['users'],
        );

        $headers = ['X-Total-Count' => (string) $result['total']];
        $link = $this->link($request, $page, $perPage, $result['total']);
        if ($link !== '') {
            $headers['Link'] = $link;
        }

        return response()->json([
            'users' => $users,
            'aud' => (string) config('supabase-auth.jwt.audience', 'authenticated'),
        ], 200, $headers);
    }

    public function store(AdminCreateUserRequest $request): JsonResponse
    {
        try {
            $user = $this->users->create($request->validated(), $request->user());
        } catch (AdminUserException $e) {
            return $this->refusal($e);
        }

        return response()->json($this->represent($user));
    }

    public function show(string $user): JsonResponse
    {
        try {
            return response()->json($this->represent($this->users->find($user)));
        } catch (AdminUserException $e) {
            return $this->refusal($e);
        }
    }

    public function update(AdminUpdateUserRequest $request, string $user): JsonResponse
    {
        try {
            $target = $this->users->update($this->users->find($user), $request->validated(), $request, $request->user());
        } catch (AdminUserException $e) {
            return $this->refusal($e);
        }

        return response()->json($this->represent($target));
    }

    public function destroy(AdminDeleteUserRequest $request, string $user): JsonResponse
    {
        try {
            $this->users->delete($this->users->find($user), $request->soft(), $request->user());
        } catch (AdminUserException $e) {
            return $this->refusal($e);
        }

        return response()->json((object) []);
    }

    /**
     * @return array<string, mixed>
     */
    private function represent(Authenticatable $user): array
    {
        return UserRepresentation::withFactors(
            $user,
            MfaFactor::query()->where('user_id', $user->getAuthIdentifier())->orderBy('created_at')->get(),
        );
    }

    private function refusal(AdminUserException $e): JsonResponse
    {
        return $this->error($e->getMessage(), $e->reason, $e->status, $e->reason);
    }

    /**
     * The `Link` header of GoTrue (`<...?page=2&per_page=50>; rel="next",
     * <...?page=9&per_page=50>; rel="last"`): `page` comes first, the
     * supabase-js parser reads it right after the first `=`.
     */
    private function link(Request $request, int $page, int $perPage, int $total): string
    {
        $last = max(1, (int) ceil($total / $perPage));
        $url = static fn (int $number): string => '<'.$request->url().'?page='.$number.'&per_page='.$perPage.'>';
        $links = [];

        if ($page < $last) {
            $links[] = $url($page + 1).'; rel="next"';
        }

        if ($total > 0) {
            $links[] = $url($last).'; rel="last"';
        }

        return implode(', ', $links);
    }
}
