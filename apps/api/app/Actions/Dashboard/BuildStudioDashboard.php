<?php

declare(strict_types=1);

namespace App\Actions\Dashboard;

use App\Actions\Backups\ListBackupArchives;
use App\Models\Accounting\Entry;
use App\Models\Accounting\Period;
use App\Models\AlertRule;
use App\Models\AlertState;
use App\Models\Payment;
use App\Models\SmsMessage;
use App\Services\Payments\PaymentMoney;
use App\Services\Sms\SmsHealth;
use App\Services\Studio\Advisor\AdvisorService;
use App\Services\Studio\DatabaseProbe;
use App\Services\Studio\MaintenanceMode;
use App\Services\Studio\PlatformFeatures;
use App\Services\Studio\Reports\DatabaseReport;
use App\Services\Studio\Reports\TrafficReport;
use Closure;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use SupabaseLaravel\Rls\RlsManager;
use Throwable;

/**
 * The blocks of the home page of an administrator, read from the services of
 * the Studio screens (never re-queried differently) and cached for a minute
 * per period and per state of the bricks.
 *
 * Every block is computed on its own: a block that throws or exceeds the
 * database time limit answers `['available' => false]` and the others stay.
 * A block of a brick that is off is absent (not `available: false`). Nothing
 * secret is read, and no phone number: only counts and states. The advisor is
 * read from its cache only: the dashboard never starts an analysis.
 */
class BuildStudioDashboard
{
    /** Period => days. */
    public const PERIODS = ['24h' => 1, '7d' => 7, '30d' => 30];

    public const DEFAULT_PERIOD = '7d';

    public const CACHE_SECONDS = 60;

    /** Milliseconds a block may spend in the database. */
    public const BLOCK_TIMEOUT_MS = 3000;

    /** Hours without a backup after which the dashboard warns. */
    public const BACKUP_STALE_HOURS = 26;

    /** The traffic report keeps 1 h, 24 h and 7 d: a longer period is read over 7 d. */
    private const TRAFFIC_PERIOD = ['24h' => '24h', '7d' => '7d', '30d' => '7d'];

    public function __construct(private readonly PlatformFeatures $features) {}

    /**
     * @return array<string, mixed>
     */
    public function handle(string $period = self::DEFAULT_PERIOD): array
    {
        $period = array_key_exists($period, self::PERIODS) ? $period : self::DEFAULT_PERIOD;
        $states = $this->features->states();
        $key = 'studio.dashboard.'.$period.'.'.md5((string) json_encode($states));

        /** @var array<string, mixed> */
        return Cache::remember($key, self::CACHE_SECONDS, fn (): array => $this->build($period, $states));
    }

    /**
     * @param  array<string, string>  $states
     * @return array<string, mixed>
     */
    private function build(string $period, array $states): array
    {
        $since = now()->subDays(self::PERIODS[$period]);
        $on = fn (string $brick): bool => ($states[$brick] ?? PlatformFeatures::ALL) !== PlatformFeatures::OFF;

        $blocks = [
            'alerts' => $on('alerts') ? fn (): array => $this->alerts() : null,
            'traffic' => $on('metrics') ? fn (): array => $this->traffic($period) : null,
            'payments' => $on('payments') ? fn (): array => $this->payments($since) : null,
            'accounting' => $on('accounting') ? fn (): array => $this->accounting() : null,
            'sms' => fn (): array => $this->sms($since),
            'backups' => fn (): array => $this->backups(),
            'advisor' => fn (): array => $this->advisor(),
            'database' => fn (): array => $this->database(),
            'sync' => $on('sync') ? fn (): array => $this->sync($since) : null,
            'maintenance' => fn (): array => $this->maintenance(),
        ];

        $out = ['period' => $period, 'generated_at' => now()->toIso8601String(), 'features' => $states];

        foreach ($blocks as $name => $compute) {
            if ($compute !== null) {
                $out[$name] = $this->block($compute);
            }
        }

        return $out;
    }

    /**
     * One block, isolated: its own database time limit (a savepoint when a
     * transaction is open), and a failure becomes `available: false`.
     *
     * @param  Closure(): array<string, mixed>  $compute
     * @return array<string, mixed>
     */
    private function block(Closure $compute): array
    {
        try {
            /** @var array<string, mixed> $data */
            $data = DB::transaction(function () use ($compute): array {
                DB::statement('set local statement_timeout = '.(int) self::BLOCK_TIMEOUT_MS);

                return $compute();
            });

            return ['available' => true] + $data;
        } catch (Throwable) {
            return ['available' => false];
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function alerts(): array
    {
        $rules = AlertRule::query()->where('enabled', true)->get();
        $states = AlertState::query()->whereIn('rule_id', $rules->pluck('id'))->get()->keyBy('rule_id');
        $rank = array_flip(AlertRule::SEVERITIES);
        $firing = [];
        $pending = 0;

        foreach ($rules as $rule) {
            $state = $states->get($rule->id);
            if ($state?->state === AlertState::FIRING) {
                $firing[] = ['rule' => $rule, 'since' => $state->since];
            } elseif ($state?->state === AlertState::PENDING) {
                $pending++;
            }
        }

        usort($firing, fn (array $a, array $b): int => [$rank[$b['rule']->severity] ?? 0, $a['since']?->getTimestamp() ?? 0] <=> [$rank[$a['rule']->severity] ?? 0, $b['since']?->getTimestamp() ?? 0]);
        $worst = $firing[0] ?? null;

        return [
            'rules' => $rules->count(),
            'firing' => count($firing),
            'pending' => $pending,
            'most_severe' => $worst === null ? null : [
                'name' => DatabaseProbe::clean($worst['rule']->name),
                'severity' => $worst['rule']->severity,
                'since' => $worst['since']?->toIso8601String(),
            ],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function traffic(string $period): array
    {
        $effective = self::TRAFFIC_PERIOD[$period];
        $report = app(TrafficReport::class)->report($effective);
        /** @var array<string, mixed> $totals */
        $totals = $report['totals'];

        return [
            'enabled' => (bool) $report['enabled'],
            'covers' => $effective,
            'requests' => (int) $totals['requests'],
            'error_rate_5xx' => (float) $totals['error_rate_5xx'],
            'p95_ms' => $totals['p95_ms'] ?? null,
            'series' => array_map(static fn (array $slot): int => (int) $slot['requests'], (array) $report['series']),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function payments(Carbon $since): array
    {
        $collected = Payment::query()
            ->where('status', Payment::SUCCEEDED)->where('paid_at', '>=', $since)
            ->selectRaw('currency, sum(amount) as total, count(*) as payments')->groupBy('currency')->orderBy('currency')->get();

        $counts = Payment::query()->where('created_at', '>=', $since)->selectRaw('status, count(*) as total')->groupBy('status')->pluck('total', 'status');
        $won = (int) ($counts[Payment::SUCCEEDED] ?? 0) + (int) ($counts[Payment::REFUNDING] ?? 0) + (int) ($counts[Payment::REFUNDED] ?? 0);
        $ended = $won + (int) ($counts[Payment::FAILED] ?? 0) + (int) ($counts[Payment::EXPIRED] ?? 0) + (int) ($counts[Payment::CANCELLED] ?? 0);

        return [
            'collected' => $collected->map(fn (Payment $row): array => [
                'currency' => (string) $row->currency,
                'amount' => (int) $row->getAttribute('total'),
                'payments' => (int) $row->getAttribute('payments'),
                'exponent' => PaymentMoney::exponent((string) $row->currency),
            ])->all(),
            'total' => (int) $counts->sum(),
            'success_rate' => $ended > 0 ? round($won * 100 / $ended, 1) : null,
            'pending' => Payment::query()->where('status', Payment::PENDING)->count(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function accounting(): array
    {
        $closed = Period::query()->with('fiscalYear')->whereNotNull('closed_at')->orderByDesc('ends_on')->first();

        return [
            'drafts' => Entry::query()->where('status', Entry::DRAFT)->count(),
            'last_closed_period' => $closed === null ? null : [
                'year' => $closed->fiscalYear?->year,
                'number' => $closed->number,
                'starts_on' => $closed->starts_on->toDateString(),
                'ends_on' => $closed->ends_on->toDateString(),
                'closed_at' => $closed->closed_at?->toIso8601String(),
            ],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function sms(Carbon $since): array
    {
        $counts = SmsMessage::query()->where('created_at', '>=', $since)->selectRaw('status, count(*) as total')->groupBy('status')->pluck('total', 'status');
        $gateways = [];

        foreach (app(SmsHealth::class)->report()['providers'] as $provider) {
            if ($provider['configured']) {
                $gateways[] = [
                    'name' => $provider['name'],
                    'reachable' => $provider['reachable'],
                    'device_online' => $provider['device_online'],
                ];
            }
        }

        return [
            'sent' => (int) ($counts[SmsMessage::SENT] ?? 0) + (int) ($counts[SmsMessage::DELIVERED] ?? 0),
            'delivered' => (int) ($counts[SmsMessage::DELIVERED] ?? 0),
            'failed' => (int) ($counts[SmsMessage::FAILED] ?? 0),
            'queued' => (int) ($counts[SmsMessage::QUEUED] ?? 0),
            'gateways' => $gateways,
            'gateway_offline_minutes' => app(SmsHealth::class)->gatewayOfflineMinutes(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function backups(): array
    {
        $latest = app(ListBackupArchives::class)->handle()[0] ?? null;
        $at = $latest === null ? null : Carbon::createFromTimestamp($latest['last_modified']);
        $age = $at === null ? null : round($at->diffInMinutes(now()) / 60, 1);

        return [
            'last_at' => $at?->toIso8601String(),
            'age_hours' => $age,
            'stale' => $age === null || $age > self::BACKUP_STALE_HOURS,
            'threshold_hours' => self::BACKUP_STALE_HOURS,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function advisor(): array
    {
        $summary = app(AdvisorService::class)->cachedSummary();

        return $summary === null
            ? ['cached' => false, 'critical' => null, 'warning' => null, 'info' => null, 'checked_at' => null]
            : ['cached' => true, 'critical' => $summary['critical'], 'warning' => $summary['warning'], 'info' => $summary['info'], 'checked_at' => $summary['checked_at']];
    }

    /**
     * @return array<string, mixed>
     */
    private function database(): array
    {
        $overview = app(DatabaseReport::class)->overview();

        if (! $overview['available']) {
            throw new RuntimeException('database overview unavailable');
        }

        return [
            'size_bytes' => $overview['size_bytes'],
            'connections' => $overview['connections'],
            'max_connections' => $overview['max_connections'],
            'connections_percent' => $overview['connections_percent'],
        ];
    }

    /**
     * Mutations received from the devices over the period (ledger of the
     * offline synchronisation): the accounts that pushed, the mutations and
     * those that were not applied (conflict, gone, refused).
     *
     * @return array<string, mixed>
     */
    private function sync(Carbon $since): array
    {
        $rls = app(RlsManager::class);

        $row = $rls->asService(fn (): ?object => $rls->connection()->selectOne(
            "select count(distinct user_id) as accounts, count(*) as mutations,
                    count(*) filter (where outcome->>'status' not in ('applied', 'merged')) as rejected
               from public.sync_mutations where created_at >= ?",
            [$since->toDateTimeString()],
        ));

        return [
            'accounts' => (int) ($row->accounts ?? 0),
            'mutations' => (int) ($row->mutations ?? 0),
            'rejected' => (int) ($row->rejected ?? 0),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function maintenance(): array
    {
        $state = app(MaintenanceMode::class)->describe();

        return [
            'active' => (bool) $state['active'],
            'pending' => (bool) $state['pending'],
            'until' => $state['until'],
            'scheduled_at' => $state['scheduled_at'],
        ];
    }
}
