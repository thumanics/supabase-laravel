<?php

declare(strict_types=1);

namespace App\Services\Studio\Advisor;

use App\Services\Studio\DatabaseProbe;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Runs the rules of config studio.advisor.rules, each one on its own: a rule
 * that fails is reported unavailable and never breaks the others. The
 * findings are cached (config studio.advisor.cache_seconds); the dismissals
 * (table studio_advisor_dismissals) are applied on every read, so a dismissal
 * shows at once.
 */
class AdvisorService
{
    public const CACHE_KEY = 'studio.advisor.report';

    private const SEVERITY_ORDER = [Finding::CRITICAL => 0, Finding::WARNING => 1, Finding::INFO => 2];

    public function __construct(private readonly DatabaseProbe $probe) {}

    /**
     * @return list<AdvisorRule>
     */
    public function rules(): array
    {
        $rules = [];
        foreach ((array) config('studio.advisor.rules', []) as $class) {
            $rule = app($class);
            if ($rule instanceof AdvisorRule) {
                $rules[] = $rule;
            }
        }

        return $rules;
    }

    public function knows(string $ruleId): bool
    {
        foreach ($this->rules() as $rule) {
            if ($rule->id() === $ruleId) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return array{checked_at: string, cached: bool, rules: list<array<string, mixed>>, findings: list<array<string, mixed>>, summary: array<string, int>}
     */
    public function report(bool $refresh = false): array
    {
        if ($refresh) {
            Cache::forget(self::CACHE_KEY);
        }

        $cached = true;
        /** @var array{checked_at: string, rules: list<array<string, mixed>>, findings: list<array<string, mixed>>} $computed */
        $computed = Cache::remember(self::CACHE_KEY, max(1, (int) config('studio.advisor.cache_seconds', 60)), function () use (&$cached): array {
            $cached = false;

            return $this->compute();
        });

        $dismissed = $this->dismissed();
        $findings = array_map(static function (array $finding) use ($dismissed): array {
            $finding['dismissed'] = isset($dismissed[$finding['rule']."\0".$finding['object']]);

            return $finding;
        }, $computed['findings']);

        $open = array_filter($findings, static fn (array $finding): bool => ! $finding['dismissed']);

        return [
            'checked_at' => $computed['checked_at'],
            'cached' => $cached,
            'rules' => $computed['rules'],
            'findings' => $findings,
            'summary' => [
                'critical' => count(array_filter($open, static fn (array $f): bool => $f['severity'] === Finding::CRITICAL)),
                'warning' => count(array_filter($open, static fn (array $f): bool => $f['severity'] === Finding::WARNING)),
                'info' => count(array_filter($open, static fn (array $f): bool => $f['severity'] === Finding::INFO)),
                'dismissed' => count($findings) - count($open),
            ],
        ];
    }

    /**
     * What the cached report says (open findings per severity), without ever
     * running the rules: null when no report is cached right now. For the
     * dashboard, which must not trigger a full analysis.
     *
     * @return array{checked_at: string, critical: int, warning: int, info: int}|null
     */
    public function cachedSummary(): ?array
    {
        /** @var array<string, mixed>|null $computed */
        $computed = Cache::get(self::CACHE_KEY);

        if (! is_array($computed) || ! is_array($computed['findings'] ?? null)) {
            return null;
        }

        $dismissed = $this->dismissed();
        $count = ['critical' => 0, 'warning' => 0, 'info' => 0];

        foreach ($computed['findings'] as $finding) {
            if (isset($dismissed[$finding['rule']."\0".$finding['object']])) {
                continue;
            }
            $severity = (string) $finding['severity'];
            if (isset($count[$severity])) {
                $count[$severity]++;
            }
        }

        return ['checked_at' => (string) $computed['checked_at']] + $count;
    }

    public function dismiss(string $rule, string $object, ?int $userId): void
    {
        DB::table('studio_advisor_dismissals')->updateOrInsert(
            ['rule' => $rule, 'object' => $object],
            ['dismissed_by' => $userId, 'created_at' => now()],
        );
    }

    public function restore(string $rule, string $object): bool
    {
        return DB::table('studio_advisor_dismissals')->where('rule', $rule)->where('object', $object)->delete() > 0;
    }

    /**
     * @return array{checked_at: string, rules: list<array<string, mixed>>, findings: list<array<string, mixed>>}
     */
    private function compute(): array
    {
        $statuses = [];
        $findings = [];

        foreach ($this->rules() as $rule) {
            $status = [
                'id' => $rule->id(),
                'category' => $rule->category(),
                'available' => true,
                'reason' => null,
                'hint' => null,
                'count' => 0,
            ];

            try {
                $found = $rule->run();
                $status['count'] = count($found);
                foreach ($found as $finding) {
                    $findings[] = $finding->toArray($rule->id(), $rule->category());
                }
            } catch (RuleUnavailable $e) {
                $status['available'] = false;
                $status['reason'] = $e->reason;
                $status['hint'] = $e->hint;
            } catch (Throwable $e) {
                $status['available'] = false;
                $status['reason'] = $this->probe->reason($e);
            }

            $statuses[] = $status;
        }

        usort($findings, static fn (array $a, array $b): int => [self::SEVERITY_ORDER[$a['severity']] ?? 9, $a['category'], $a['rule'], $a['object']]
            <=> [self::SEVERITY_ORDER[$b['severity']] ?? 9, $b['category'], $b['rule'], $b['object']]);

        return ['checked_at' => now()->toIso8601String(), 'rules' => $statuses, 'findings' => $findings];
    }

    /**
     * @return array<string, true> keyed "rule\0object"
     */
    private function dismissed(): array
    {
        $keys = [];

        try {
            foreach (DB::table('studio_advisor_dismissals')->get(['rule', 'object']) as $row) {
                $keys[$row->rule."\0".$row->object] = true;
            }
        } catch (Throwable) {
            // The migration did not run yet: nothing is dismissed.
        }

        return $keys;
    }
}
