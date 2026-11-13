<?php

declare(strict_types=1);

namespace App\Http\Controllers\Chat;

use App\Http\Controllers\Controller;
use App\Http\Requests\Chat\ChatRequest;
use App\Http\Requests\Chat\MemberRequest;
use App\Models\Chat\Channel;
use App\Models\Chat\Member;
use App\Services\Chat\ChatAccess;
use App\Services\Chat\ChatProfiles;
use Illuminate\Http\JsonResponse;
use Illuminate\Validation\ValidationException;

/**
 * Members of a channel and their roles.
 *
 * - anybody joins a public channel; a private one is joined by invitation;
 * - owners and moderators invite;
 * - owners change roles and remove anybody; moderators remove plain members;
 * - a member leaves, except the last owner of a channel that still has
 *   other members (hand the channel over first). The last member leaving
 *   deletes the channel.
 * - a direct conversation has exactly its two accounts, for ever.
 */
class MemberController extends Controller
{
    public function __construct(
        private readonly ChatAccess $access,
        private readonly ChatProfiles $profiles,
    ) {}

    public function index(ChatRequest $request, string $channel): JsonResponse
    {
        $model = $this->access->channel($channel);

        if (! $model->isPublic()) {
            $this->access->member($model, $request->userId());
        }

        $members = Member::query()->where('channel_id', $model->id)->orderBy('id')->get();
        $profiles = $this->profiles->forIds($members->pluck('user_id'));
        $rank = array_flip(Member::ROLES);

        return new JsonResponse(['data' => $members
            ->sortBy(fn (Member $member): int => $rank[$member->role] ?? 9)
            ->values()
            ->map(fn (Member $member): array => $this->present($member, $profiles[$member->user_id] ?? null))]);
    }

    public function store(MemberRequest $request, string $channel): JsonResponse
    {
        $model = $this->openChannel($channel);

        abort_unless($this->access->member($model, $request->userId())->isStaff(), 403);

        $ids = $request->userIds();
        $active = $this->profiles->activeIds($ids);

        if (count($active) !== count($ids)) {
            throw ValidationException::withMessages(['user_ids' => __('chat.cannot_invite')]);
        }

        $present = Member::query()->where('channel_id', $model->id)->whereIn('user_id', $active)->pluck('user_id')->all();

        foreach (array_diff($active, array_map('intval', $present)) as $id) {
            Member::query()->create(['channel_id' => $model->id, 'user_id' => $id, 'role' => Member::ROLE_MEMBER]);
        }

        return $this->index($request, $channel)->setStatusCode(201);
    }

    public function update(MemberRequest $request, string $channel, int $user): JsonResponse
    {
        $model = $this->openChannel($channel);

        abort_unless($this->access->member($model, $request->userId())->isOwner(), 403);

        $target = $this->access->membership($model, $user);
        abort_if($target === null, 404, 'Member not found.');

        $role = (string) $request->validated('role');

        if ($target->isOwner() && $role !== Member::ROLE_OWNER && $this->isLastOwner($model, $target)) {
            throw ValidationException::withMessages(['role' => __('chat.keeps_owner')]);
        }

        $target->update(['role' => $role]);

        return new JsonResponse(['data' => $this->present($target, $this->profiles->find($target->user_id))]);
    }

    public function destroy(ChatRequest $request, string $channel, int $user): JsonResponse
    {
        if ($user === $request->userId()) {
            return $this->leave($request, $channel);
        }

        $model = $this->openChannel($channel);
        $actor = $this->access->member($model, $request->userId());
        $target = $this->access->membership($model, $user);

        abort_if($target === null, 404, 'Member not found.');
        abort_unless($actor->isOwner() || ($actor->role === Member::ROLE_MODERATOR && $target->role === Member::ROLE_MEMBER), 403);

        $target->delete();

        return new JsonResponse(null, 204);
    }

    public function join(ChatRequest $request, string $channel): JsonResponse
    {
        $model = $this->access->channel($channel);

        abort_unless($model->isPublic(), 403, 'This channel is joined by invitation.');

        $member = $this->access->membership($model, $request->userId())
            ?? Member::query()->create(['channel_id' => $model->id, 'user_id' => $request->userId(), 'role' => Member::ROLE_MEMBER]);

        return new JsonResponse(['data' => $this->present($member, $this->profiles->find($member->user_id))]);
    }

    public function leave(ChatRequest $request, string $channel): JsonResponse
    {
        $model = $this->openChannel($channel);
        $member = $this->access->member($model, $request->userId());

        if ($member->isOwner() && $this->isLastOwner($model, $member)) {
            if (Member::query()->where('channel_id', $model->id)->whereKeyNot($member->id)->exists()) {
                abort(409, 'Hand the channel over to another owner before leaving it.');
            }

            $model->delete();

            return new JsonResponse(null, 204);
        }

        $member->delete();

        return new JsonResponse(null, 204);
    }

    /**
     * A channel whose members can change: not a direct conversation.
     */
    private function openChannel(string $id): Channel
    {
        $channel = $this->access->channel($id);

        abort_if($channel->isDirect(), 403, 'The members of a direct conversation cannot change.');

        return $channel;
    }

    private function isLastOwner(Channel $channel, Member $owner): bool
    {
        return ! Member::query()
            ->where('channel_id', $channel->id)
            ->where('role', Member::ROLE_OWNER)
            ->whereKeyNot($owner->id)
            ->exists();
    }

    /**
     * @param  array{id: int, first_name: string|null, last_name: string|null, active: bool}|null  $profile
     * @return array<string, mixed>
     */
    private function present(Member $member, ?array $profile): array
    {
        return [
            'user_id' => $member->user_id,
            'role' => $member->role,
            'first_name' => $profile['first_name'] ?? null,
            'last_name' => $profile['last_name'] ?? null,
            'active' => $profile['active'] ?? false,
            'joined_at' => $member->created_at?->toIso8601String(),
        ];
    }
}
