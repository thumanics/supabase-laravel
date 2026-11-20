<?php

declare(strict_types=1);

namespace App\Http\Controllers\Studio;

use App\Models\Accounting\Account;
use App\Models\Accounting\Entry;
use App\Models\Accounting\FiscalYear;
use App\Models\Accounting\Journal;
use App\Models\Accounting\ModuleRule;
use App\Models\Accounting\Period;
use App\Models\Module;
use App\Models\User;
use App\Services\Accounting\AccountingException;
use App\Services\Accounting\AccountingSettings;
use App\Services\Accounting\FiscalCalendar;
use App\Services\Accounting\ModuleRulePoster;
use App\Services\Accounting\SyscohadaChart;
use App\Services\Payments\PaymentMoney;
use App\Services\Payments\PaymentProviders;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Studio > Comptabilité: chart of accounts, journals, settings and rules, periods.
 *
 * - GET  accounting/meta                       currencies, settings, journals, counts
 * - GET/POST/PUT accounting/accounts           chart (number never changes)
 * - GET/POST/PUT accounting/journals
 * - GET/PUT accounting/rules                   settings + payments mapping + module rules
 * - POST/PUT/DELETE accounting/rules/modules   a module mapping
 * - POST accounting/rules/modules/{id}/preview | generate
 * - GET  accounting/periods, POST accounting/periods/{id}/close (reauth)
 */
class AccountingSetupController extends AccountingController
{
    public function meta(AccountingSettings $settings): JsonResponse
    {
        return new JsonResponse(['data' => [
            'settings' => $settings->all(),
            'currencies' => PaymentMoney::EXPONENTS,
            'journals' => Journal::query()->orderBy('code')->get()->map->toApi()->all(),
            'journal_types' => Journal::TYPES,
            'account_types' => Account::TYPES,
            'reports' => ['journal', 'ledger', 'balance', 'entries'],
            'providers' => PaymentProviders::ALL,
            'separators' => AccountingSettings::SEPARATORS,
            'decimals' => AccountingSettings::DECIMALS,
            'date_formats' => AccountingSettings::DATE_FORMATS,
        ]]);
    }

    // ---- Chart of accounts -------------------------------------------------

    public function accounts(Request $request): JsonResponse
    {
        $query = Account::query()->orderBy('number');

        if (is_string($request->query('class')) && preg_match('/^[1-9]$/', (string) $request->query('class')) === 1) {
            $query->where('class', (int) $request->query('class'));
        }
        if ($request->query('active') === '1' || $request->query('active') === '0') {
            $query->where('active', $request->query('active') === '1');
        }
        if (is_string($request->query('q')) && trim((string) $request->query('q')) !== '') {
            $like = '%'.str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], trim((string) $request->query('q'))).'%';
            $query->where(fn ($q) => $q->where('number', 'like', $like)->orWhere('label', 'ilike', $like)->orWhere('label_en', 'ilike', $like));
        }

        return new JsonResponse(['data' => ['items' => $query->get()->map->toApi()->all()]]);
    }

    public function storeAccount(Request $request): JsonResponse
    {
        $data = $request->validate([
            'number' => ['required', 'string', 'regex:'.Account::NUMBER_PATTERN, Rule::unique('accounting_accounts', 'number')],
            'label' => ['required', 'string', 'max:200'],
            'label_en' => ['nullable', 'string', 'max:200'],
            'label_pt' => ['nullable', 'string', 'max:200'],
            'type' => ['nullable', 'string', Rule::in(Account::TYPES)],
        ]);

        $account = Account::query()->create([
            'number' => $data['number'],
            'label' => $data['label'],
            'label_en' => $data['label_en'] ?? null,
            'label_pt' => $data['label_pt'] ?? null,
            'class' => (int) $data['number'][0],
            'type' => $data['type'] ?? SyscohadaChart::typeOf($data['number']),
            'active' => true,
        ]);

        $this->audit($request, 'account_created', ['number' => $account->number]);

        return new JsonResponse(['data' => $account->toApi()], 201);
    }

    public function updateAccount(Request $request, int $account): JsonResponse
    {
        $model = Account::query()->findOrFail($account);
        $data = $request->validate([
            'label' => ['sometimes', 'required', 'string', 'max:200'],
            'label_en' => ['nullable', 'string', 'max:200'],
            'label_pt' => ['nullable', 'string', 'max:200'],
            'type' => ['sometimes', 'string', Rule::in(Account::TYPES)],
            'active' => ['sometimes', 'boolean'],
        ]);

        $model->fill($data)->save();
        $this->audit($request, 'account_updated', ['number' => $model->number, 'active' => $model->active]);

        return new JsonResponse(['data' => $model->toApi()]);
    }

    // ---- Journals ----------------------------------------------------------

    public function journals(): JsonResponse
    {
        return new JsonResponse(['data' => ['items' => Journal::query()->orderBy('code')->get()->map->toApi()->all()]]);
    }

    public function storeJournal(Request $request): JsonResponse
    {
        $data = $request->validate([
            'code' => ['required', 'string', 'regex:/^[A-Z0-9]{2,8}$/', Rule::unique('accounting_journals', 'code')],
            'label' => ['required', 'string', 'max:200'],
            'type' => ['required', 'string', Rule::in(Journal::TYPES)],
        ]);

        $journal = Journal::query()->create($data + ['active' => true]);
        $this->audit($request, 'journal_created', ['code' => $journal->code]);

        return new JsonResponse(['data' => $journal->toApi()], 201);
    }

    public function updateJournal(Request $request, int $journal): JsonResponse
    {
        $model = Journal::query()->findOrFail($journal);
        $data = $request->validate([
            'label' => ['sometimes', 'required', 'string', 'max:200'],
            'type' => ['sometimes', 'string', Rule::in(Journal::TYPES)],
            'active' => ['sometimes', 'boolean'],
        ]);

        $model->fill($data)->save();
        $this->audit($request, 'journal_updated', ['code' => $model->code, 'active' => $model->active]);

        return new JsonResponse(['data' => $model->toApi()]);
    }

    // ---- Settings and rules ------------------------------------------------

    public function rules(AccountingSettings $settings): JsonResponse
    {
        return new JsonResponse(['data' => [
            'settings' => $settings->all(),
            'modules' => Module::query()->orderBy('label')->get()->map(fn (Module $m): array => [
                'id' => $m->id,
                'slug' => $m->slug,
                'label' => $m->label,
                'fields' => array_map(fn (array $f): array => ['key' => $f['key'], 'label' => $f['label'] ?? $f['key'], 'type' => $f['type'] ?? 'text'], $m->fieldDefinitions()),
            ])->all(),
            'module_rules' => ModuleRule::query()->orderBy('id')->get()->map(fn (ModuleRule $r): array => $this->ruleRow($r))->all(),
        ]]);
    }

    public function updateSettings(Request $request, AccountingSettings $settings): JsonResponse
    {
        $data = $request->validate([
            'fiscal_start_month' => ['sometimes', 'integer', 'between:1,12'],
            'default_currency' => ['sometimes', 'string', Rule::in(array_keys(PaymentMoney::EXPONENTS))],
            'csv_separator' => ['sometimes', 'string', Rule::in(AccountingSettings::SEPARATORS)],
            'csv_decimal' => ['sometimes', 'string', Rule::in(AccountingSettings::DECIMALS)],
            'csv_date_format' => ['sometimes', 'string', Rule::in(AccountingSettings::DATE_FORMATS)],
            'payments' => ['sometimes', 'array'],
            'payments.enabled' => ['sometimes', 'boolean'],
            'payments.journal' => ['sometimes', 'string', Rule::exists('accounting_journals', 'code')->where('active', true)],
            'payments.credit_account' => ['sometimes', 'string', 'regex:'.Account::NUMBER_PATTERN],
            'payments.fee_account' => ['sometimes', 'string', 'regex:'.Account::NUMBER_PATTERN],
            'payments.treasury' => ['sometimes', 'array'],
            'payments.treasury.*' => ['string', 'regex:'.Account::NUMBER_PATTERN],
        ]);

        if (isset($data['fiscal_start_month']) && $data['fiscal_start_month'] !== $settings->startMonth()
            && Entry::query()->exists()) {
            throw ValidationException::withMessages(['fiscal_start_month' => ['locked']]);
        }

        $accounts = array_filter([
            'payments.credit_account' => $data['payments']['credit_account'] ?? null,
            'payments.fee_account' => $data['payments']['fee_account'] ?? null,
            ...collect($data['payments']['treasury'] ?? [])->mapWithKeys(fn ($n, $p): array => ["payments.treasury.{$p}" => $n])->all(),
        ]);

        foreach ($accounts as $field => $number) {
            if (! Account::query()->where('number', $number)->where('active', true)->where('type', '<>', 'heading')->exists()) {
                throw ValidationException::withMessages([$field => ['unknown_account']]);
            }
        }

        foreach (array_keys((array) ($data['payments']['treasury'] ?? [])) as $provider) {
            if (! PaymentProviders::exists((string) $provider)) {
                throw ValidationException::withMessages(['payments.treasury' => ['unknown_provider']]);
            }
        }

        $settings->update($data);
        $this->audit($request, 'settings_updated', ['keys' => array_keys($data)]);

        return new JsonResponse(['data' => ['settings' => $settings->all()]]);
    }

    public function storeModuleRule(Request $request, ModuleRulePoster $poster): JsonResponse
    {
        $rule = $this->saveRule($request, $poster, new ModuleRule);
        $this->audit($request, 'module_rule_saved', ['rule' => $rule->id, 'module' => $rule->module_id]);

        return new JsonResponse(['data' => $this->ruleRow($rule)], 201);
    }

    public function updateModuleRule(Request $request, ModuleRulePoster $poster, int $rule): JsonResponse
    {
        $model = $this->saveRule($request, $poster, ModuleRule::query()->findOrFail($rule));
        $this->audit($request, 'module_rule_saved', ['rule' => $model->id, 'module' => $model->module_id]);

        return new JsonResponse(['data' => $this->ruleRow($model)]);
    }

    public function destroyModuleRule(Request $request, int $rule): JsonResponse
    {
        $model = ModuleRule::query()->findOrFail($rule);
        $model->delete();
        $this->audit($request, 'module_rule_deleted', ['rule' => $model->id]);

        return new JsonResponse(['data' => ['id' => $model->id]]);
    }

    public function previewModuleRule(Request $request, ModuleRulePoster $poster, int $rule): JsonResponse
    {
        [$from, $to] = $this->range($request);

        return new JsonResponse(['data' => $poster->preview(ModuleRule::query()->with('module')->findOrFail($rule), $from, $to)]);
    }

    public function generateModuleRule(Request $request, ModuleRulePoster $poster, int $rule): JsonResponse
    {
        [$from, $to] = $this->range($request);
        /** @var User $admin */
        $admin = $request->user();
        $model = ModuleRule::query()->with('module')->findOrFail($rule);
        $result = $poster->generate($model, $from, $to, $admin->id);

        $this->audit($request, 'module_rule_generated', ['rule' => $model->id, 'from' => $from->toDateString(), 'to' => $to->toDateString()] + $result['totals']);

        return new JsonResponse(['data' => $result]);
    }

    // ---- Periods -----------------------------------------------------------

    public function periods(FiscalCalendar $calendar): JsonResponse
    {
        $calendar->fiscalYearFor(Carbon::today());

        $years = FiscalYear::query()->with('periods')->orderByDesc('starts_on')->get();
        $drafts = Entry::query()->where('status', 'draft')->get(['entry_date']);

        return new JsonResponse(['data' => ['years' => $years->map(fn (FiscalYear $y): array => [
            'id' => $y->id,
            'year' => $y->year,
            'starts_on' => $y->starts_on->toDateString(),
            'ends_on' => $y->ends_on->toDateString(),
            'periods' => $y->periods->map(fn (Period $p): array => [
                'id' => $p->id,
                'number' => $p->number,
                'starts_on' => $p->starts_on->toDateString(),
                'ends_on' => $p->ends_on->toDateString(),
                'closed' => $p->isClosed(),
                'closed_at' => $p->closed_at?->toIso8601String(),
                'drafts' => $drafts->filter(fn ($e): bool => $e->entry_date->between($p->starts_on, $p->ends_on))->count(),
            ])->all(),
        ])->all()]]);
    }

    public function closePeriod(Request $request, FiscalCalendar $calendar, int $period): JsonResponse
    {
        /** @var User $admin */
        $admin = $request->user();
        $model = Period::query()->findOrFail($period);

        try {
            $validated = $calendar->close($model, $admin->id);
        } catch (AccountingException $e) {
            return $this->refuse($e);
        }

        $this->audit($request, 'period_closed', ['period' => $model->id, 'from' => $model->starts_on->toDateString(), 'validated' => $validated]);

        return new JsonResponse(['data' => ['id' => $model->id, 'closed' => true, 'validated' => $validated]]);
    }

    // ---- Helpers -----------------------------------------------------------

    private function saveRule(Request $request, ModuleRulePoster $poster, ModuleRule $rule): ModuleRule
    {
        $data = $request->validate([
            'module_id' => ['required', 'integer', Rule::exists('modules', 'id')->whereNull('deleted_at')],
            'name' => ['required', 'string', 'max:200'],
            'active' => ['sometimes', 'boolean'],
            'config' => ['required', 'array'],
        ]);

        $module = Module::query()->findOrFail($data['module_id']);
        $config = $poster->validateConfig($module, $data['config']);

        $rule->fill(['module_id' => $module->id, 'name' => $data['name'], 'active' => $data['active'] ?? true, 'config' => $config])->save();

        return $rule;
    }

    /**
     * @return array{0: Carbon, 1: Carbon}
     */
    private function range(Request $request): array
    {
        $data = $request->validate(['from' => ['required', 'date_format:Y-m-d'], 'to' => ['required', 'date_format:Y-m-d', 'after_or_equal:from']]);

        return [Carbon::parse($data['from']), Carbon::parse($data['to'])];
    }

    /**
     * @return array<string, mixed>
     */
    private function ruleRow(ModuleRule $rule): array
    {
        return ['id' => $rule->id, 'module_id' => $rule->module_id, 'name' => $rule->name, 'active' => $rule->active, 'config' => $rule->config];
    }
}
