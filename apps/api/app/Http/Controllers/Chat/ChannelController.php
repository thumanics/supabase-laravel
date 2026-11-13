<?php

declare(strict_types=1);

namespace App\Http\Controllers\Chat;

use App\Actions\Chat\SummarizeChannels;
use App\Http\Controllers\Controller;
use App\Http\Requests\Chat\ChatRequest;
use App\Http\Requests\Chat\MemberRequest;
use App\Http\Requests\Chat\SearchRequest;
use App\Http\Requests\Chat\StoreChannelRequest;
use App\Http\Resources\Chat\ChannelResource;
use App\Models\Chat\Channel;
use App\Models\Chat\Member;
use App\Services\Chat\ChatAccess;
use App\Services\Chat\ChatProfiles;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Channels of the chat: the caller's conversations, the directory of public
 * channels, creation, direct conversations, renaming and deletion.
 *
 * Every query runs under the caller's database role (`rls` middleware):
 * the row policies of the migration create_chat_tables are the barrier,
 * the checks below only give a clean answer before the database refuses.
 */
class ChannelController extends Controller
{
    public function __construct(
        private readonly ChatAccess $access,
        private readonly SummarizeChannels $summaries,
        private readonly ChatProfiles $profiles,
    ) {}

    public function index(ChatRequest $request): AnonymousResourceCollection
    {
        return ChannelResource::collection($this->summaries->forUser($request->userId()));
    }

    public function directory(SearchRequest $request): AnonymousResourceCollection
    {
        return ChannelResource::collection($this->summaries->directory($request->userId(), $request->term()));
    }

    /**
     * People picker (new direct conversation, invitations, mentions).
     */
    public function users(SearchRequest $request): JsonResponse
    {
        return new JsonResponse(['data' => $this->profiles->search($request->term())]);
    }

    public function show(ChatRequest $request, string $channel): ChannelResource
    {
        return new ChannelResource($this->summaries->one($this->access->channel($channel), $request->userId()));
    }

    public function store(StoreChannelRequest $request): JsonResponse
    {
        $userId = $request->userId();
        $invited = array_values(array_diff($this->profiles->activeIds($request->memberIds()), [$userId]));

        $channel = $this->guardName(fn (): Channel => Channel::query()->create([
            'type' => $request->validated('type', Channel::TYPE_PUBLIC),
            'name' => $request->validated('name'),
            'topic' => $request->validated('topic'),
            'created_by' => $userId,
        ]));

        foreach ($invited as $id) {
            Member::query()->create(['channel_id' => $channel->id, 'user_id' => $id, 'role' => Member::ROLE_MEMBER]);
        }

        return (new ChannelResource($this->summaries->one($channel, $userId)))->response()->setStatusCode(201);
    }

    /**
     * The direct conversation with another account, opened once per pair
     * by chat.open_direct().
     */
    public function direct(MemberRequest $request): ChannelResource
    {
        $peer = (int) $request->validated('user_id');

        if ($this->profiles->activeIds([$peer]) === []) {
            throw ValidationException::withMessages(['user_id' => __('chat.unreachable')]);
        }

        $row = DB::selectOne('select chat.open_direct(?) as id', [$peer]);

        return new ChannelResource($this->summaries->one($this->access->channel((string) $row?->id), $request->userId()));
    }

    public function update(StoreChannelRequest $request, string $channel): ChannelResource
    {
        $model = $this->access->channel($channel);

        abort_if($model->isDirect(), 403, 'A direct conversation has no settings.');
        abort_unless($this->access->member($model, $request->userId())->isStaff(), 403);

        $this->guardName(fn (): bool => $model->update($request->safe()->only(['name', 'topic', 'type', 'avatar_path'])));

        return new ChannelResource($this->summaries->one($model, $request->userId()));
    }

    public function destroy(ChatRequest $request, string $channel): JsonResponse
    {
        $model = $this->access->channel($channel);

        abort_if($model->isDirect(), 403, 'A direct conversation cannot be deleted.');
        abort_unless($this->access->member($model, $request->userId())->isOwner(), 403);

        $model->delete();

        return new JsonResponse(null, 204);
    }

    /**
     * Runs a write that may hit the unique name of the channels. The
     * savepoint keeps the request transaction usable after the refusal; a
     * name held by a private channel the caller cannot see answers the
     * same (names are unique, like the object names of a storage bucket).
     *
     * @template T
     *
     * @param  callable(): T  $write
     * @return T
     */
    private function guardName(callable $write): mixed
    {
        try {
            return DB::transaction($write);
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages(['name' => __('chat.name_taken')]);
        }
    }
}
