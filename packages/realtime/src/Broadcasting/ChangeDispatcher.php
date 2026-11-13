<?php

declare(strict_types=1);

namespace SupabaseLaravel\Realtime\Broadcasting;

use Illuminate\Auth\AuthManager;
use Illuminate\Auth\EloquentUserProvider;
use Illuminate\Broadcasting\Channel;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Auth\UserProvider;
use Illuminate\Contracts\Config\Repository;
use Psr\Log\LoggerInterface;
use SupabaseLaravel\Realtime\Authorization\AccountState;
use SupabaseLaravel\Realtime\Contracts\BatchVisibility;
use SupabaseLaravel\Realtime\Contracts\BulkVisibility;
use SupabaseLaravel\Realtime\Contracts\ChangeConsumer;
use SupabaseLaravel\Realtime\Contracts\Visibility;
use SupabaseLaravel\Realtime\Events\PostgresChange;
use SupabaseLaravel\Realtime\Outbox\OutboxEntry;
use SupabaseLaravel\Realtime\Publications\Publication;
use SupabaseLaravel\Realtime\Publications\PublicationRegistry;
use SupabaseLaravel\Realtime\Subscriptions\SubscriptionStore;

/**
 * Decides who receives a change and dispatches the PostgresChange event
 * (through the event dispatcher of the moment, so Event::fake() sees it):
 *
 *  - `table` visibility: one broadcast on private-realtime.{table}; joining
 *    that channel was the whole check (TableAccessAuthorizer);
 *  - `row` visibility: every subscriber of the table is loaded again and
 *    must still be an active account (AccountState: verified, not blocked)
 *    on EVERY broadcast, DELETE included: a subscription outlives the
 *    request that authorised it (TTL), a block must not. Then the row is
 *    re-read under the role and claims of each subscriber
 *    (Visibility::canSeeRow, i.e. the RLS policies) and the change goes on
 *    private-realtime.user.{id} to those who see it, and only them. A
 *    DELETE, whose row is gone, carries the primary key only and reaches
 *    every active subscriber, as in Supabase
 *    (https://supabase.com/docs/guides/realtime/postgres-changes:
 *    "delete events are not filtered by RLS").
 *
 * A change of a table that is not published (any more) is dropped.
 *
 * Registered ChangeConsumers (packages/webhooks...) receive every change
 * that passed the publication check, whether or not somebody is subscribed:
 * a webhook fires on a table nobody is watching live.
 */
class ChangeDispatcher
{
    /** Pusher refuses more than 100 channels per trigger. */
    public const CHANNELS_PER_BROADCAST = 100;

    /** @var list<ChangeConsumer> */
    protected array $consumers = [];

    /** @var array<string, array{0: float, 1: ?Authenticatable}> */
    protected array $accounts = [];

    /** @var array<string, array<string, array<string, true>>> table → subscriber → keys of the rows they may read */
    protected array $primed = [];

    /** @var array<string, array<string, true>> table → keys answered by the last prime() */
    protected array $primedKeys = [];

    public function __construct(
        protected PublicationRegistry $registry,
        protected SubscriptionStore $subscriptions,
        protected Visibility $visibility,
        protected PayloadBuilder $payloads,
        protected AuthManager $auth,
        protected Repository $config,
        protected LoggerInterface $log,
    ) {}

    /**
     * Returns the channels the change was broadcast to.
     *
     * @return list<string>
     */
    public function dispatch(OutboxEntry $entry): array
    {
        $publication = $this->registry->find($entry->table);

        if ($publication === null || $entry->schema !== 'public' || ! $publication->captures($entry->operation)) {
            $this->log->info("realtime: change {$entry->id} of unpublished table {$entry->schema}.{$entry->table} dropped.");

            return [];
        }

        foreach ($this->consumers as $consumer) {
            $consumer->consume($entry, $publication);
        }

        if ($this->deliveredElsewhere($entry->table)) {
            return [];
        }

        $channels = $publication->isRowLevel()
            ? $this->userChannels($entry, $publication)
            : [new PrivateChannel($this->channelName('table', ['table' => $entry->table]))];

        if ($channels === []) {
            return [];
        }

        $payload = $this->payloads->build($entry, $publication);
        $name = (string) $this->config->get('realtime.event', 'postgres_changes');

        foreach (array_chunk($channels, self::CHANNELS_PER_BROADCAST) as $chunk) {
            PostgresChange::dispatch($chunk, $name, $payload);
        }

        return array_map(static fn (Channel $channel): string => (string) $channel, $channels);
    }

    /**
     * Start of a drain pass: forget what was cached by the previous one.
     */
    public function flush(): void
    {
        // A table published or unpublished from the Studio while the
        // listener runs is taken into account within
        // config('realtime.publications_ttl') seconds, without a catalog
        // query on every pass.
        $this->registry->refresh();
        $this->payloads->flush();

        foreach ($this->consumers as $consumer) {
            $consumer->flush();
        }
    }

    /**
     * Register a consumer of the drained changes (once per instance).
     */
    public function addConsumer(ChangeConsumer $consumer): void
    {
        if (! in_array($consumer, $this->consumers, true)) {
            $this->consumers[] = $consumer;
        }
    }

    /**
     * @return list<ChangeConsumer>
     */
    public function consumers(): array
    {
        return $this->consumers;
    }

    /**
     * @return list<Channel>
     */
    protected function userChannels(OutboxEntry $entry, Publication $publication): array
    {
        $subscribers = $this->subscriptions->subscribers($entry->table);

        if ($subscribers === []) {
            return [];
        }

        if ($entry->operation !== 'DELETE' && ! $entry->hasKey()) {
            $this->log->warning("realtime: table {$entry->table} has no primary key, its {$entry->operation} cannot be checked row by row and is dropped.");

            return [];
        }

        $channels = [];
        $provider = $this->userProvider();

        foreach ($subscribers as $id) {
            // The account as it is NOW: a subscriber blocked or no longer
            // verified since they joined receives nothing, DELETE included.
            $user = $this->account($provider, $id);

            if (! $user instanceof Authenticatable || ! AccountState::isActive($user)) {
                continue;
            }

            if ($entry->operation !== 'DELETE' && ! $this->sees($user, $id, $entry)) {
                continue;
            }

            $channels[] = new PrivateChannel($this->channelName('user', ['id' => (string) $id]));
        }

        return $channels;
    }

    /**
     * A table whose changes a consumer already delivers another way (config
     * realtime.delivered_elsewhere): the consumers still see every change,
     * but nothing is sent subscriber by subscriber.
     */
    protected function deliveredElsewhere(string $table): bool
    {
        return in_array($table, (array) $this->config->get('realtime.delivered_elsewhere', []), true);
    }

    /**
     * Called with a whole batch before its entries are dispatched: for the
     * tables published row by row, asks once per subscriber which rows of
     * the batch they may read, instead of once per subscriber and per change.
     * Only single-column keys are grouped; anything else, and whatever could
     * not be answered, is still checked row by row in dispatch().
     *
     * @param  list<OutboxEntry>  $entries
     */
    public function prime(array $entries): void
    {
        $this->primed = [];
        $this->primedKeys = [];

        $visibility = $this->visibility;

        if (! $visibility instanceof BatchVisibility) {
            return;
        }

        $keys = [];

        foreach ($entries as $entry) {
            if ($entry->operation === 'DELETE' || $entry->schema !== 'public' || count($entry->rowKey) !== 1) {
                continue;
            }

            $keys[$entry->table][(string) array_key_first($entry->rowKey)][(string) array_values($entry->rowKey)[0]] = true;
        }

        $provider = $this->userProvider();

        foreach ($keys as $table => $columns) {
            $publication = $this->registry->find($table);
            $column = (string) array_key_first($columns);
            $values = array_map('strval', array_keys($columns[$column]));

            if (count($columns) !== 1 || count($values) < 2 || $publication === null || ! $publication->isRowLevel() || $this->deliveredElsewhere($table)) {
                continue;
            }

            $users = [];
            $subscribers = $this->subscriptions->subscribers($table);
            $this->loadAccounts($provider, $subscribers);

            foreach ($subscribers as $id) {
                $user = $this->account($provider, $id);

                if ($user instanceof Authenticatable && AccountState::isActive($user)) {
                    $users[$id] = $user;
                }
            }

            // Every subscriber in one round trip when the database can do it,
            // else one round trip per subscriber.
            $answers = $visibility instanceof BulkVisibility
                ? $visibility->visibleKeysByUser($users, $table, $column, $values)
                : null;

            foreach ($users as $id => $user) {
                $visible = $answers === null
                    ? $visibility->visibleKeys($user, $table, $column, $values)
                    : ($answers[(string) $id] ?? []);

                if ($visible !== null) {
                    $this->primed[$table][(string) $id] = array_fill_keys($visible, true);
                }
            }

            $this->primedKeys[$table] = array_fill_keys($values, true);
        }
    }

    /**
     * Whether a subscriber may read the row of a change: the answer prime()
     * prepared for the batch when there is one, else a check of that row.
     */
    protected function sees(Authenticatable $user, int|string $id, OutboxEntry $entry): bool
    {
        if (count($entry->rowKey) === 1) {
            $value = (string) array_values($entry->rowKey)[0];
            $answers = $this->primed[$entry->table][(string) $id] ?? null;

            if ($answers !== null && isset($this->primedKeys[$entry->table][$value])) {
                return isset($answers[$value]);
            }
        }

        return $this->visibility->canSeeRow($user, $entry->table, $entry->rowKey);
    }

    /**
     * Loads in one query the subscribers that are not remembered, with what
     * their claims are built from (roles and permissions), instead of a few
     * queries per subscriber. Only for an Eloquent provider; any other one
     * keeps loading account by account.
     *
     * @param  list<int|string>  $ids
     */
    protected function loadAccounts(?UserProvider $provider, array $ids): void
    {
        if (! $provider instanceof EloquentUserProvider) {
            return;
        }

        $now = microtime(true);
        $ttl = max(0, (int) $this->config->get('realtime.subscriber_cache_ms', 2000)) / 1000;
        $missing = array_values(array_filter(
            $ids,
            fn (int|string $id): bool => ! isset($this->accounts[(string) $id]) || $now - $this->accounts[(string) $id][0] >= $ttl,
        ));

        if (count($missing) < 2 || $ttl <= 0.0) {
            return;
        }

        $model = $provider->createModel();
        $relations = array_values(array_filter(
            ['roles.permissions', 'permissions'],
            static fn (string $relation): bool => method_exists($model, explode('.', $relation)[0]),
        ));

        foreach (array_chunk($missing, 1000) as $chunk) {
            foreach ($model->newQuery()->whereKey($chunk)->with($relations)->get() as $user) {
                $this->accounts[(string) $user->getAuthIdentifier()] = [$now, $user];
            }
        }
    }

    /**
     * A subscriber, loaded at most once per short moment (same reason and
     * same setting as the claims in RlsVisibility): a blocked account stops
     * receiving within that moment, not within the request.
     */
    protected function account(?UserProvider $provider, int|string $id): ?Authenticatable
    {
        $key = (string) $id;
        $now = microtime(true);
        $ttl = max(0, (int) $this->config->get('realtime.subscriber_cache_ms', 2000)) / 1000;

        if (isset($this->accounts[$key]) && $now - $this->accounts[$key][0] < $ttl) {
            return $this->accounts[$key][1];
        }

        if (count($this->accounts) > 5000) {
            $this->accounts = [];
        }

        return ($this->accounts[$key] = [$now, $provider?->retrieveById($id)])[1];
    }

    /**
     * The provider that loads a subscriber from their id: the configured one,
     * else the provider of the default guard (`auth.defaults.provider` is not
     * set in a standard config/auth.php).
     */
    protected function userProvider(): ?UserProvider
    {
        $name = $this->config->get('realtime.user_provider');

        if (! is_string($name) || $name === '') {
            $guard = (string) $this->config->get('auth.defaults.guard', 'web');
            $name = $this->config->get("auth.guards.{$guard}.provider");
        }

        return $this->auth->createUserProvider(is_string($name) && $name !== '' ? $name : null);
    }

    /**
     * @param  array<string, string>  $parameters
     */
    protected function channelName(string $kind, array $parameters): string
    {
        $pattern = (string) $this->config->get("realtime.channels.{$kind}");

        foreach ($parameters as $key => $value) {
            $pattern = str_replace('{'.$key.'}', $value, $pattern);
        }

        return $pattern;
    }
}
