<?php

declare(strict_types=1);

namespace App\Services\Accounting;

use App\Models\Accounting\Account;
use App\Models\Accounting\Entry;
use App\Models\Accounting\Journal;
use App\Models\Accounting\ModuleRule;
use App\Models\Module;
use App\Models\ModuleRecord;
use App\Services\Payments\PaymentMoney;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Turns the records of a runtime module into entries, from a mapping an
 * administrator defines per module:
 *
 *   journal         code of the journal
 *   date_field      a `date` or `datetime` field: the date of the entry
 *   amount_field    a `number` field: the amount in major units of the currency
 *   label_template  text with {field_key} placeholders
 *   piece_field     optional field holding the piece reference
 *   debit / credit  {"account": "411"} fixed, or {"field": "key"} a text or
 *                   select field that holds the account number
 *   condition       optional {"field": "key", "value": "validée"}
 *   currency        currency of the amounts (default: the accounting default)
 *
 * Every field it names must exist in the module schema with the right type.
 * Preview first, then generate (drafts), then validate. A record gives one
 * entry (source `module:<id>` / record id / `main`).
 */
class ModuleRulePoster
{
    public const PREVIEW_ROWS = 200;

    private const DATE_TYPES = ['date', 'datetime'];

    private const ACCOUNT_FIELD_TYPES = ['text', 'select'];

    private const PIECE_TYPES = ['text', 'number', 'select', 'email', 'phone'];

    private const CONDITION_TYPES = ['text', 'select', 'number', 'boolean', 'email', 'phone'];

    public function __construct(
        private readonly AccountingSettings $settings,
        private readonly EntryService $entries,
        private readonly FiscalCalendar $calendar,
    ) {}

    /**
     * @param  array<string, mixed>  $config
     * @return array<string, mixed> the normalised mapping
     *
     * @throws ValidationException
     */
    public function validateConfig(Module $module, array $config): array
    {
        $types = [];

        foreach ($module->fieldDefinitions() as $field) {
            $types[(string) $field['key']] = (string) ($field['type'] ?? 'text');
        }

        $errors = [];
        $field = function (string $name, array $allowed, bool $required = true) use ($config, $types, &$errors): ?string {
            $key = $config[$name] ?? null;

            if ($key === null || $key === '') {
                if ($required) {
                    $errors["config.{$name}"][] = 'required';
                }

                return null;
            }

            if (! is_string($key) || ! isset($types[$key])) {
                $errors["config.{$name}"][] = 'unknown_field';

                return null;
            }

            if (! in_array($types[$key], $allowed, true)) {
                $errors["config.{$name}"][] = 'wrong_type';

                return null;
            }

            return $key;
        };

        $journal = (string) ($config['journal'] ?? '');

        if (! Journal::query()->where('code', $journal)->where('active', true)->exists()) {
            $errors['config.journal'][] = 'unknown_journal';
        }

        $currency = strtoupper((string) ($config['currency'] ?? $this->settings->currency()));

        if (! PaymentMoney::known($currency)) {
            $errors['config.currency'][] = 'unknown_currency';
        }

        $template = trim((string) ($config['label_template'] ?? ''));

        if ($template === '' || mb_strlen($template) > 200) {
            $errors['config.label_template'][] = 'invalid';
        }

        preg_match_all('/\{([a-z][a-z0-9_]*)\}/', $template, $found);

        foreach ($found[1] as $key) {
            if (! isset($types[$key])) {
                $errors['config.label_template'][] = 'unknown_field';
            }
        }

        $normalised = [
            'journal' => $journal,
            'currency' => $currency,
            'date_field' => $field('date_field', self::DATE_TYPES),
            'amount_field' => $field('amount_field', ['number']),
            'label_template' => $template,
            'piece_field' => $field('piece_field', self::PIECE_TYPES, false),
        ];

        foreach (['debit', 'credit'] as $side) {
            $spec = $config[$side] ?? null;

            if (! is_array($spec)) {
                $errors["config.{$side}"][] = 'required';

                continue;
            }

            if (isset($spec['field']) && $spec['field'] !== '') {
                $key = $spec['field'];

                if (! is_string($key) || ! isset($types[$key])) {
                    $errors["config.{$side}"][] = 'unknown_field';
                } elseif (! in_array($types[$key], self::ACCOUNT_FIELD_TYPES, true)) {
                    $errors["config.{$side}"][] = 'wrong_type';
                } else {
                    $normalised[$side] = ['field' => $key];
                }
            } else {
                $number = (string) ($spec['account'] ?? '');

                if (preg_match(Account::NUMBER_PATTERN, $number) !== 1 || ! Account::query()->where('number', $number)->where('active', true)->where('type', '<>', 'heading')->exists()) {
                    $errors["config.{$side}"][] = 'unknown_account';
                } else {
                    $normalised[$side] = ['account' => $number];
                }
            }
        }

        $condition = $config['condition'] ?? null;

        if (is_array($condition) && ($condition['field'] ?? '') !== '') {
            $key = $this->conditionField($condition['field'], $types, $errors);

            if ($key !== null) {
                $normalised['condition'] = ['field' => $key, 'value' => (string) ($condition['value'] ?? '')];
            }
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        return $normalised;
    }

    /**
     * What the rule would do for the records of the period.
     *
     * @return array{rows: list<array<string, mixed>>, totals: array<string, int>, truncated: bool}
     */
    public function preview(ModuleRule $rule, Carbon $from, Carbon $to): array
    {
        return $this->run($rule, $from, $to, null, false);
    }

    /**
     * Creates the draft entries of the records that have none yet.
     *
     * @return array{rows: list<array<string, mixed>>, totals: array<string, int>, truncated: bool}
     */
    public function generate(ModuleRule $rule, Carbon $from, Carbon $to, ?int $userId): array
    {
        return $this->run($rule, $from, $to, $userId, true);
    }

    /**
     * @return array{rows: list<array<string, mixed>>, totals: array<string, int>, truncated: bool}
     */
    private function run(ModuleRule $rule, Carbon $from, Carbon $to, ?int $userId, bool $write): array
    {
        $module = $rule->module;
        $config = $rule->config;
        $currency = (string) $config['currency'];
        $sourceType = 'module:'.$module->id;
        $rows = [];
        $totals = ['records' => 0, 'new' => 0, 'created' => 0, 'existing' => 0, 'errors' => 0, 'amount' => 0];
        $truncated = false;

        $query = ModuleRecord::query()->where('module_id', $module->id);

        foreach ($query->lazyById(500) as $record) {
            $data = $this->recordData($record);

            if (isset($config['condition']) && $this->text($data[$config['condition']['field']] ?? null) !== $config['condition']['value']) {
                continue;
            }

            $date = $this->date($data[$config['date_field']] ?? null);

            if ($date === null || $date->lt($from->copy()->startOfDay()) || $date->gt($to->copy()->startOfDay())) {
                continue;
            }

            $totals['records']++;
            $row = ['record_id' => $record->id, 'date' => $date->toDateString(), 'status' => 'new', 'error' => null, 'entry_id' => null];
            $minor = AccountingMoney::fromRecordValue($data[$config['amount_field']] ?? null, $currency);
            $row['amount'] = $minor;
            $row['label'] = $this->label((string) $config['label_template'], $data);
            $row['piece_ref'] = isset($config['piece_field']) ? $this->text($data[$config['piece_field']] ?? null) : null;
            $row['debit_account'] = $this->accountOf($config['debit'], $data);
            $row['credit_account'] = $this->accountOf($config['credit'], $data);

            $existing = Entry::query()->where('source_type', $sourceType)->where('source_id', (string) $record->id)->where('source_kind', 'main')->first();

            if ($existing !== null) {
                $row['status'] = 'existing';
                $row['entry_id'] = $existing->id;
                $totals['existing']++;
            } elseif ($minor === null) {
                $row = $this->fail($row, 'invalid_amount', $totals);
            } elseif ($this->calendar->isClosed($date)) {
                $row = $this->fail($row, AccountingException::PERIOD_CLOSED, $totals);
            } elseif (! $this->usable($row['debit_account']) || ! $this->usable($row['credit_account'])) {
                $row = $this->fail($row, AccountingException::INVALID_ACCOUNT, $totals);
            } else {
                $totals['new']++;
                $totals['amount'] += $minor;

                if ($write) {
                    $row = $this->write($row, $config, $sourceType, $currency, $minor, $date, $userId, $totals);
                }
            }

            if (count($rows) < self::PREVIEW_ROWS) {
                $rows[] = $row;
            } else {
                $truncated = true;
            }
        }

        return ['rows' => $rows, 'totals' => $totals, 'truncated' => $truncated];
    }

    /**
     * @param  array<string, mixed>  $row
     * @param  array<string, mixed>  $config
     * @param  array<string, int>  $totals
     * @return array<string, mixed>
     */
    private function write(array $row, array $config, string $sourceType, string $currency, int $minor, Carbon $date, ?int $userId, array &$totals): array
    {
        try {
            $entry = DB::transaction(fn (): Entry => $this->entries->create([
                'journal' => (string) $config['journal'],
                'date' => $date,
                'label' => (string) ($row['label'] ?: 'Écriture'),
                'piece_ref' => $row['piece_ref'],
                'currency' => $currency,
                'source' => [$sourceType, (string) $row['record_id'], 'main'],
            ], [
                ['account' => $row['debit_account'], 'debit' => $minor, 'credit' => 0, 'label' => $row['label']],
                ['account' => $row['credit_account'], 'debit' => 0, 'credit' => $minor, 'label' => $row['label']],
            ], $userId));

            $row['status'] = 'created';
            $row['entry_id'] = $entry->id;
            $totals['created']++;
        } catch (AccountingException $e) {
            $totals['new']--;
            $totals['amount'] -= $minor;
            $row = $this->fail($row, $e->reason, $totals);
        } catch (UniqueConstraintViolationException) {
            $totals['new']--;
            $totals['amount'] -= $minor;
            $row['status'] = 'existing';
            $totals['existing']++;
        }

        return $row;
    }

    /**
     * @param  array<string, mixed>  $row
     * @param  array<string, int>  $totals
     * @return array<string, mixed>
     */
    private function fail(array $row, string $reason, array &$totals): array
    {
        $totals['errors']++;
        $row['status'] = 'error';
        $row['error'] = $reason;

        return $row;
    }

    /**
     * @return array<string, mixed>
     */
    private function recordData(ModuleRecord $record): array
    {
        return array_filter((array) $record->data, 'is_string', ARRAY_FILTER_USE_KEY);
    }

    private function usable(?string $number): bool
    {
        return $number !== null && Account::query()->where('number', $number)->where('active', true)->where('type', '<>', 'heading')->exists();
    }

    /**
     * @param  array<string, mixed>  $spec
     * @param  array<string, mixed>  $data
     */
    private function accountOf(array $spec, array $data): ?string
    {
        if (isset($spec['account'])) {
            return (string) $spec['account'];
        }

        $value = $this->text($data[$spec['field']] ?? null);

        return $value !== null && preg_match(Account::NUMBER_PATTERN, trim($value)) === 1 ? trim($value) : null;
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function label(string $template, array $data): string
    {
        return trim((string) preg_replace_callback('/\{([a-z][a-z0-9_]*)\}/', fn (array $m): string => $this->text($data[$m[1]] ?? null) ?? '', $template));
    }

    private function text(mixed $value): ?string
    {
        if (is_bool($value)) {
            return $value ? 'true' : 'false';
        }

        if (is_array($value)) {
            return implode(', ', array_map(fn ($v): string => is_scalar($v) ? (string) $v : '', $value));
        }

        return is_scalar($value) ? (string) $value : null;
    }

    private function date(mixed $value): ?Carbon
    {
        if (! is_string($value) || preg_match('/^(\d{4})-(\d{2})-(\d{2})/', $value, $m) !== 1 || ! checkdate((int) $m[2], (int) $m[3], (int) $m[1])) {
            return null;
        }

        return Carbon::create((int) $m[1], (int) $m[2], (int) $m[3])->startOfDay();
    }

    /**
     * @param  array<string, string>  $types
     * @param  array<string, list<string>>  $errors
     */
    private function conditionField(mixed $key, array $types, array &$errors): ?string
    {
        if (! is_string($key) || ! isset($types[$key])) {
            $errors['config.condition'][] = 'unknown_field';

            return null;
        }

        if (! in_array($types[$key], self::CONDITION_TYPES, true)) {
            $errors['config.condition'][] = 'wrong_type';

            return null;
        }

        return $key;
    }
}
