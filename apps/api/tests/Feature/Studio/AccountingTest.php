<?php

declare(strict_types=1);

namespace Tests\Feature\Studio;

use App\Events\PaymentStatusChanged;
use App\Models\Accounting\Account;
use App\Models\Accounting\Entry;
use App\Models\Accounting\Journal;
use App\Models\Accounting\ModuleRule;
use App\Models\Module;
use App\Models\ModuleRecord;
use App\Models\Payment;
use App\Models\PaymentEvent;
use App\Models\PlatformSetting;
use App\Models\User;
use App\Services\Accounting\AccountingException;
use App\Services\Accounting\AccountingReports;
use App\Services\Accounting\AccountingSettings;
use App\Services\Accounting\EntryService;
use App\Services\Accounting\FiscalCalendar;
use App\Services\Accounting\ModuleRulePoster;
use App\Services\Accounting\PaymentPoster;
use App\Services\Accounting\ReportFilters;
use App\Services\Accounting\SyscohadaChart;
use App\Services\Studio\PlatformFeatures;
use App\Services\Studio\PlatformSettings;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use SupabaseLaravel\Rls\Facades\Rls;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Tests\Feature\Auth\AuthTestCase;

/**
 * SYSCOHADA accounting: the chart, the entries and what the database holds
 * (balance, immutability, numbering), the payments and module records as
 * sources, the closing of periods, the statements and their files, the gates.
 */
class AccountingTest extends AuthTestCase
{
    /** @var array<string, mixed> */
    private array $device = ['jar' => []];

    protected function setUp(): void
    {
        parent::setUp();

        Cache::flush();
        app(PlatformFeatures::class);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    // ---- Chart -----------------------------------------------------------------

    public function test_the_syscohada_chart_and_the_journals_are_seeded_and_the_seed_only_adds_what_is_missing(): void
    {
        $this->assertGreaterThan(120, Account::query()->count());

        foreach (['1', '9', '411', '4411', '4452', '447', '471', '521', '571', '5511', '5512', '5513', '601', '604', '605', '631', '658', '701', '704', '706', '707', '758'] as $number) {
            $this->assertTrue(Account::query()->where('number', $number)->exists(), "account {$number}");
        }

        $this->assertSame(5, Account::query()->where('number', '5513')->value('class'));
        $this->assertSame(['AC', 'BQ', 'CA', 'MM', 'OD', 'VT'], Journal::query()->orderBy('code')->pluck('code')->all());
        $this->assertSame('heading', Account::query()->where('number', '7')->value('type'));

        Account::query()->where('number', '706')->update(['label' => 'Cotisations', 'active' => false]);
        Account::query()->where('number', '605')->delete();

        $added = SyscohadaChart::seedMissing();

        $this->assertSame(['accounts' => 1, 'journals' => 0], $added);
        $this->assertSame('Cotisations', Account::query()->where('number', '706')->value('label'));
        $this->assertFalse((bool) Account::query()->where('number', '706')->value('active'));
    }

    public function test_the_database_refuses_an_account_whose_class_is_not_its_first_digit_or_whose_number_is_not_digits(): void
    {
        $this->assertRefused(fn () => DB::table('accounting_accounts')->insert(['number' => '4X1', 'label' => 'x', 'class' => 4, 'type' => 'general', 'created_at' => now(), 'updated_at' => now()]));
        $this->assertRefused(fn () => DB::table('accounting_accounts')->insert(['number' => '4111', 'label' => 'x', 'class' => 5, 'type' => 'general', 'created_at' => now(), 'updated_at' => now()]));
    }

    // ---- Database guarantees -----------------------------------------------------

    public function test_the_database_rejects_an_unbalanced_entry_at_commit(): void
    {
        $this->assertRefused(function (): void {
            DB::transaction(function (): void {
                $this->rawDraft(['debit' => 1000, 'credit' => 0], ['debit' => 0, 'credit' => 900]);
                DB::statement('set constraints all immediate');
            });
        }, 'not balanced');
    }

    public function test_the_database_rejects_an_entry_with_a_single_line_and_a_line_with_both_sides(): void
    {
        $this->assertRefused(function (): void {
            DB::transaction(function (): void {
                $id = $this->rawEntry();
                $this->rawLine($id, 1, '5511', 500, 0);
                DB::statement('set constraints all immediate');
            });
        }, 'at least two lines');

        $this->assertRefused(function (): void {
            $id = $this->rawEntry();
            $this->rawLine($id, 1, '5511', 500, 500);
        });
    }

    public function test_a_balanced_entry_passes_the_deferred_trigger_and_a_later_change_that_unbalances_it_does_not(): void
    {
        $id = null;
        DB::transaction(function () use (&$id): void {
            $id = $this->rawDraft(['debit' => 700, 'credit' => 0], ['debit' => 0, 'credit' => 700]);
            DB::statement('set constraints all immediate');
        });

        $this->assertRefused(function () use ($id): void {
            DB::transaction(function () use ($id): void {
                DB::table('accounting_entry_lines')->where('entry_id', $id)->where('line_no', 2)->update(['credit' => 650]);
                DB::statement('set constraints all immediate');
            });
        }, 'not balanced');
    }

    public function test_a_validated_entry_and_its_lines_are_immutable_in_the_database(): void
    {
        $entry = $this->validatedEntry();

        $this->assertRefused(fn () => DB::table('accounting_entries')->where('id', $entry->id)->update(['label' => 'changed']), 'validated');
        $this->assertRefused(fn () => DB::table('accounting_entries')->where('id', $entry->id)->delete(), 'validated');
        $this->assertRefused(fn () => DB::table('accounting_entry_lines')->where('entry_id', $entry->id)->update(['debit' => 1]), 'validated');
        $this->assertRefused(fn () => DB::table('accounting_entry_lines')->where('entry_id', $entry->id)->delete(), 'validated');
        $this->assertRefused(fn () => $this->rawLine($entry->id, 9, '5511', 5, 0), 'validated');

        $draft = $this->draftEntry();
        DB::table('accounting_entries')->where('id', $draft->id)->delete();
        $this->assertFalse(Entry::query()->whereKey($draft->id)->exists());
    }

    public function test_the_service_refuses_what_the_database_would(): void
    {
        $service = app(EntryService::class);
        $head = ['journal' => 'OD', 'date' => Carbon::today(), 'label' => 'Test', 'currency' => 'XOF'];

        $this->expectRefusal(AccountingException::UNBALANCED, fn () => $service->create($head, [
            ['account' => '5511', 'debit' => 100, 'credit' => 0], ['account' => '706', 'debit' => 0, 'credit' => 90],
        ]));
        $this->expectRefusal(AccountingException::INVALID_ACCOUNT, fn () => $service->create($head, [
            ['account' => '7', 'debit' => 100, 'credit' => 0], ['account' => '706', 'debit' => 0, 'credit' => 100],
        ]));
        $this->expectRefusal(AccountingException::INVALID_ACCOUNT, fn () => $service->create($head, [
            ['account' => '999999', 'debit' => 100, 'credit' => 0], ['account' => '706', 'debit' => 0, 'credit' => 100],
        ]));
        $this->expectRefusal(AccountingException::INVALID_ENTRY, fn () => $service->create($head, [['account' => '5511', 'debit' => 100, 'credit' => 0]]));
        $this->expectRefusal(AccountingException::INVALID_ENTRY, fn () => $service->create($head, [
            ['account' => '5511', 'debit' => 100, 'credit' => 100], ['account' => '706', 'debit' => 0, 'credit' => 0],
        ]));
        $this->expectRefusal(AccountingException::INVALID_JOURNAL, fn () => $service->create(['journal' => 'ZZ'] + $head, [
            ['account' => '5511', 'debit' => 100, 'credit' => 0], ['account' => '706', 'debit' => 0, 'credit' => 100],
        ]));

        Account::query()->where('number', '706')->update(['active' => false]);
        $this->expectRefusal(AccountingException::INVALID_ACCOUNT, fn () => $service->create($head, [
            ['account' => '5511', 'debit' => 100, 'credit' => 0], ['account' => '706', 'debit' => 0, 'credit' => 100],
        ]));
    }

    // ---- Numbering -----------------------------------------------------------------

    public function test_piece_numbers_are_sequential_per_journal_and_year_without_gap_and_the_counter_is_locked(): void
    {
        $service = app(EntryService::class);
        $sql = [];
        DB::listen(function ($query) use (&$sql): void {
            $sql[] = $query->sql;
        });

        $numbers = [];
        foreach (range(1, 3) as $i) {
            $numbers[] = $this->validatedEntry('OD', '2026-03-1'.$i)->number;
        }
        $numbers[] = $this->validatedEntry('MM', '2026-03-20')->number;

        $this->assertSame([1, 2, 3, 1], $numbers);
        $this->assertTrue(collect($sql)->contains(fn (string $q): bool => str_contains($q, 'accounting_sequences') && str_contains($q, 'for update')));

        $failure = null;
        try {
            DB::transaction(function () use ($service): void {
                $service->validate($this->draftEntry('OD', '2026-03-21'), null);
                throw new \RuntimeException('abort');
            });
        } catch (\RuntimeException $e) {
            $failure = $e;
        }
        $this->assertNotNull($failure);
        $this->assertSame(4, $this->validatedEntry('OD', '2026-03-22')->number, 'a rolled back validation gives its number back');

        $this->assertSame(4, (int) DB::table('accounting_sequences')->where('journal_id', Journal::query()->where('code', 'OD')->value('id'))->value('last_number'));
        $this->assertSame(1, Entry::query()->whereDate('entry_date', '2026-03-20')->where('status', 'validated')->count());

        $this->assertRefused(fn () => DB::table('accounting_entries')->where('id', Entry::query()->where('number', 2)->where('journal_id', Journal::query()->where('code', 'OD')->value('id'))->value('id'))->update(['number' => 9]), 'validated');
    }

    public function test_two_generations_number_the_entries_one_after_the_other(): void
    {
        [$rule] = $this->moduleRule();
        $this->records([['2026-04-02', 1000, 'validée'], ['2026-04-03', 2000, 'validée']]);

        $first = app(ModuleRulePoster::class)->generate($rule, Carbon::parse('2026-04-01'), Carbon::parse('2026-04-30'), null);
        $this->records([['2026-04-04', 3000, 'validée']]);
        $second = app(ModuleRulePoster::class)->generate($rule, Carbon::parse('2026-04-01'), Carbon::parse('2026-04-30'), null);

        $this->assertSame(2, $first['totals']['created']);
        $this->assertSame(1, $second['totals']['created']);
        $this->assertSame(2, $second['totals']['existing']);

        $ids = Entry::query()->where('status', 'draft')->orderBy('entry_date')->pluck('id')->all();
        app(EntryService::class)->validateMany($ids, null);

        $this->assertSame([1, 2, 3], Entry::query()->orderBy('number')->pluck('number')->all());
    }

    // ---- Payments ------------------------------------------------------------------

    public function test_a_succeeded_payment_is_booked_in_the_mm_journal_once(): void
    {
        $payment = $this->payment(['provider' => 'orange_money', 'amount' => 7500]);

        event(PaymentStatusChanged::for($payment, 'pending'));
        event(PaymentStatusChanged::for($payment, 'pending'));
        app(PaymentPoster::class)->post($payment);

        $entry = Entry::query()->with(['journal', 'lines.account'])->where('source_type', 'payment')->sole();

        $this->assertSame(['MM', 'validated', 1, 'XOF', $payment->reference], [$entry->journal->code, $entry->status, $entry->number, $entry->currency, $entry->piece_ref]);
        $this->assertSame($this->today(), $entry->entry_date->toDateString());
        $this->assertSame([['5512', 7500, 0], ['411', 0, 7500]], $entry->lines->map(fn ($l): array => [$l->account->number, $l->debit, $l->credit])->all());
        $this->assertSame('U'.$payment->user_id, $entry->lines[1]->third_party);
    }

    public function test_the_treasury_account_follows_the_provider_mapping_and_metadata_never_steers_the_books(): void
    {
        app(AccountingSettings::class)->update(['payments' => ['treasury' => ['wave' => '5211'], 'credit_account' => '706']]);
        // Written by whoever created the payment: an account and a fee are ignored.
        $payment = $this->payment(['amount' => 10000, 'metadata' => ['fee' => 100, 'accounting_account' => '101']]);

        app(PaymentPoster::class)->post($payment);

        $lines = Entry::query()->where('source_type', 'payment')->sole()->lines()->with('account')->get();
        $this->assertSame([['5211', 10000, 0], ['706', 0, 10000]], $lines->map(fn ($l): array => [$l->account->number, $l->debit, $l->credit])->all());
        $this->assertNull($lines[1]->third_party);
    }

    public function test_a_refund_is_a_reversing_entry_and_booking_again_creates_nothing(): void
    {
        $payment = $this->payment(['amount' => 5000]);
        app(PaymentPoster::class)->post($payment);

        $payment->forceFill(['status' => Payment::REFUNDED])->save();
        PaymentEvent::query()->create(['payment_id' => $payment->id, 'provider' => 'wave', 'type' => 'refund', 'from_status' => 'refunding', 'to_status' => 'refunded']);

        $this->assertSame(['refund'], app(PaymentPoster::class)->post($payment));
        $this->assertSame([], app(PaymentPoster::class)->post($payment));
        event(PaymentStatusChanged::for($payment, 'refunding'));

        $paid = Entry::query()->where('source_kind', 'payment')->sole();
        $refund = Entry::query()->where('source_kind', 'refund')->sole();

        $this->assertSame($paid->id, $refund->reverses_entry_id);
        $this->assertSame([['5511', 0, 5000], ['411', 5000, 0]], $refund->lines()->with('account')->get()->map(fn ($l): array => [$l->account->number, $l->debit, $l->credit])->all());
        $this->assertSame(2, Entry::query()->count());

        $filters = ReportFilters::fromArray([], 'XOF');
        $total = app(AccountingReports::class)->balance($filters)['total'];
        $this->assertSame(10000, $total['md']);
        $this->assertSame(0, $total['cd']);
    }

    public function test_an_unconfigured_account_leaves_the_payment_untouched_and_the_backfill_command_books_the_rest(): void
    {
        $old = $this->payment(['amount' => 1000, 'paid_at' => Carbon::parse('2026-01-10 08:00:00')]);
        $this->payment(['amount' => 2000, 'status' => Payment::PENDING]);

        Artisan::call('accounting:generate', ['--from' => '2026-01-01', '--to' => '2026-01-31']);
        Artisan::call('accounting:generate');

        $this->assertSame(1, Entry::query()->count());
        $this->assertSame('2026-01-10', Entry::query()->sole()->entry_date->toDateString());
        $this->assertSame($old->id, Entry::query()->sole()->source_id);

        $this->assertSame(1, Artisan::call('accounting:generate', ['--from' => 'nope']));
    }

    public function test_a_payment_in_a_closed_period_is_dated_today(): void
    {
        $payment = $this->payment(['paid_at' => Carbon::parse('2026-02-05 08:00:00')]);
        $period = app(FiscalCalendar::class)->periodFor(Carbon::parse('2026-02-05'));
        app(FiscalCalendar::class)->close($period, null);

        app(PaymentPoster::class)->post($payment);

        $this->assertSame($this->today(), Entry::query()->sole()->entry_date->toDateString());
    }

    // ---- Module mappings -------------------------------------------------------------

    public function test_a_module_mapping_is_validated_against_the_schema(): void
    {
        $this->actAs('admin');
        $module = $this->module();
        $good = $this->mappingConfig();

        $this->send($this->device, 'POST', $this->url('rules/modules'), ['module_id' => $module->id, 'name' => 'Factures', 'config' => $good])->assertCreated();

        foreach ([
            'date_field' => ['date_field' => 'montant'],
            'amount_field' => ['amount_field' => 'statut'],
            'piece_field' => ['piece_field' => 'inconnu'],
            'journal' => ['journal' => 'ZZ'],
            'debit' => ['debit' => ['account' => '7']],
            'credit' => ['credit' => ['field' => 'montant']],
            'label_template' => ['label_template' => 'Facture {absent}'],
        ] as $path => $change) {
            $this->send($this->device, 'POST', $this->url('rules/modules'), ['module_id' => $module->id, 'name' => 'Mauvaise', 'config' => $change + $good])
                ->assertStatus(422)->assertJsonValidationErrors(['config.'.$path]);
        }
    }

    public function test_a_module_mapping_previews_then_generates_drafts_then_the_period_close_validates_them(): void
    {
        $this->actAs('admin');
        $module = $this->module();
        $this->records([['2026-05-04', 150000, 'validée'], ['2026-05-20', 25000, 'brouillon'], ['2026-05-25', 40000, 'validée'], ['2026-07-01', 99, 'validée']]);
        $ruleId = $this->send($this->device, 'POST', $this->url('rules/modules'), ['module_id' => $module->id, 'name' => 'Factures', 'config' => $this->mappingConfig()])->assertCreated()->json('data.id');
        $range = ['from' => '2026-05-01', 'to' => '2026-05-31'];

        $preview = $this->send($this->device, 'POST', $this->url("rules/modules/{$ruleId}/preview"), $range)->assertOk();
        $preview->assertJsonPath('data.totals.new', 2)->assertJsonPath('data.totals.amount', 190000)->assertJsonPath('data.rows.0.debit_account', '411')
            ->assertJsonPath('data.rows.0.label', 'Facture F-001 — Société Été');
        $this->assertSame(0, Entry::query()->count(), 'a preview writes nothing');

        $this->send($this->device, 'POST', $this->url("rules/modules/{$ruleId}/generate"), $range)->assertOk()->assertJsonPath('data.totals.created', 2);
        $this->send($this->device, 'POST', $this->url("rules/modules/{$ruleId}/generate"), $range)->assertOk()->assertJsonPath('data.totals.created', 0)->assertJsonPath('data.totals.existing', 2);

        $entries = Entry::query()->with('lines.account')->orderBy('entry_date')->get();
        $this->assertSame(['draft', 'draft'], $entries->pluck('status')->all());
        $this->assertSame('F-001', $entries[0]->piece_ref);
        $this->assertSame([['411', 150000, 0], ['706', 0, 150000]], $entries[0]->lines->map(fn ($l): array => [$l->account->number, $l->debit, $l->credit])->all());

        $period = app(FiscalCalendar::class)->periodFor(Carbon::parse('2026-05-10'));
        $this->send($this->device, 'POST', $this->url("periods/{$period->id}/close"))->assertOk()->assertJsonPath('data.validated', 2);

        $this->assertSame([1, 2], Entry::query()->orderBy('number')->pluck('number')->all());
        $this->assertSame(['validated'], Entry::query()->pluck('status')->unique()->all());
    }

    public function test_a_module_record_with_an_unknown_account_or_a_closed_period_is_reported_not_booked(): void
    {
        [$rule] = $this->moduleRule(['debit' => ['field' => 'compte']]);
        $this->records([['2026-05-04', 1000, 'validée', '411'], ['2026-05-05', 1000, 'validée', '999'], ['2026-03-05', 1000, 'validée', '411']]);
        app(FiscalCalendar::class)->close(app(FiscalCalendar::class)->periodFor(Carbon::parse('2026-03-05')), null);

        $result = app(ModuleRulePoster::class)->generate($rule, Carbon::parse('2026-01-01'), Carbon::parse('2026-12-31'), null);

        $this->assertSame(1, $result['totals']['created']);
        $this->assertSame(2, $result['totals']['errors']);
        $this->assertEqualsCanonicalizing(['invalid_account', 'period_closed'], collect($result['rows'])->where('status', 'error')->pluck('error')->all());
    }

    // ---- Periods ---------------------------------------------------------------------

    public function test_closing_a_period_validates_its_drafts_and_forbids_new_entries_in_it(): void
    {
        $this->draftEntry('OD', '2026-04-10');
        $this->draftEntry('OD', '2026-04-20');
        $other = $this->draftEntry('OD', '2026-05-02');
        $calendar = app(FiscalCalendar::class);
        $period = $calendar->periodFor(Carbon::parse('2026-04-15'));

        $this->assertSame(2, $calendar->close($period, null));
        $this->assertSame(0, $calendar->close($period, null), 'closing twice does nothing');
        $this->assertSame('draft', $other->refresh()->status);
        $this->assertSame(2, Entry::query()->where('status', 'validated')->count());

        $this->expectRefusal(AccountingException::PERIOD_CLOSED, fn () => $this->draftEntry('OD', '2026-04-30'));
        $this->assertRefused(fn () => $this->rawEntry('2026-04-30'), 'closed');
        $this->assertTrue($calendar->isClosed(Carbon::parse('2026-04-01')));
        $this->assertFalse($calendar->isClosed(Carbon::parse('2026-05-01')));
    }

    public function test_fiscal_years_follow_the_start_month_and_it_is_locked_once_entries_exist(): void
    {
        $settings = app(AccountingSettings::class);
        $settings->update(['fiscal_start_month' => 7]);
        $calendar = app(FiscalCalendar::class);

        $year = $calendar->fiscalYearFor(Carbon::parse('2026-03-10'));
        $this->assertSame(['2025-07-01', '2026-06-30', 2025], [$year->starts_on->toDateString(), $year->ends_on->toDateString(), $year->year]);
        $this->assertSame(12, $year->periods()->count());
        $this->assertSame('2025-07-01', $year->periods()->first()->starts_on->toDateString());
        $this->assertSame('2026-06-30', $year->periods()->reorder('number', 'desc')->first()->ends_on->toDateString());

        $this->actAs('admin');
        $this->draftEntry('OD', '2026-03-10');
        $this->send($this->device, 'PUT', $this->url('settings'), ['fiscal_start_month' => 1])->assertStatus(422)->assertJsonValidationErrors('fiscal_start_month');
    }

    // ---- Statements ------------------------------------------------------------------

    public function test_the_three_statements_balance_and_carry_class_subtotals_and_opening_balances(): void
    {
        $this->book('2025-11-10', 'OD', [['101', 0, 500000], ['5211', 500000, 0]]);
        $this->book('2025-12-05', 'VT', [['411', 120000, 0], ['706', 0, 120000]]);
        $this->book('2026-02-03', 'VT', [['411', 80000, 0], ['706', 0, 80000]]);
        $this->book('2026-02-20', 'BQ', [['5211', 150000, 0], ['411', 0, 150000]]);
        $this->book('2026-03-01', 'AC', [['605', 30000, 0], ['401', 0, 30000]]);
        $this->draftEntry('OD', '2026-03-02');

        $reports = app(AccountingReports::class);
        $balance = $reports->balance(ReportFilters::fromArray(['from' => '2026-01-01', 'to' => '2026-12-31'], 'XOF'));
        $total = $balance['total'];

        $this->assertSame($total['od'], $total['oc'], 'opening balances');
        $this->assertSame($total['md'], $total['mc'], 'movements');
        $this->assertSame($total['cd'], $total['cc'], 'closing balances');
        $this->assertSame(260000, $total['md']);
        $this->assertSame(array_sum(array_column($balance['classes'], 'md')), $total['md']);

        $by = collect($balance['accounts'])->keyBy('number');
        $this->assertSame([500000, 150000, 650000], [$by['5211']['od'], $by['5211']['md'], $by['5211']['cd']]);
    }

    public function test_the_balance_of_a_year_carries_the_previous_result_to_account_13_so_it_balances(): void
    {
        $this->book('2025-12-05', 'VT', [['411', 120000, 0], ['706', 0, 120000]]);
        $this->book('2026-02-03', 'VT', [['411', 80000, 0], ['706', 0, 80000]]);
        $this->book('2026-02-20', 'BQ', [['5211', 150000, 0], ['411', 0, 150000]]);

        $balance = app(AccountingReports::class)->balance(ReportFilters::fromArray(['from' => '2026-01-01', 'to' => '2026-12-31'], 'XOF'));
        $by = collect($balance['accounts'])->keyBy('number');

        $this->assertSame([120000, 0], [$by['411']['od'], $by['411']['oc']]);
        $this->assertSame([0, 120000], [$by['13']['od'], $by['13']['oc']], 'the 2025 result is carried');
        $this->assertSame([0, 0], [$by['706']['od'], $by['706']['oc']]);
        $this->assertSame([0, 80000], [$by['706']['md'], $by['706']['mc']]);
        $this->assertSame([50000, 0], [$by['411']['cd'], $by['411']['cc']]);
        $this->assertSame($balance['total']['od'], $balance['total']['oc']);
        $this->assertSame($balance['total']['cd'], $balance['total']['cc']);
    }

    public function test_the_general_ledger_and_the_journal_totals_match(): void
    {
        $this->book('2026-02-03', 'VT', [['411', 80000, 0], ['706', 0, 80000]]);
        $this->book('2026-02-20', 'BQ', [['5211', 50000, 0], ['411', 0, 50000]]);
        $reports = app(AccountingReports::class);
        $filters = ReportFilters::fromArray(['from' => '2026-01-01', 'to' => '2026-12-31'], 'XOF');

        $journal = $reports->definition('journal', $filters)['rows'];
        $count = iterator_count($journal);
        $this->assertSame(4, $count);
        $this->assertSame(['', '', '', '', '', 'Total', '', 130000, 130000], $journal->getReturn());

        $ledger = $reports->definition('ledger', $filters)['rows'];
        $rows = iterator_to_array($ledger, false);
        $totalRows = array_values(array_filter($rows, fn (array $r): bool => $r['style'] === 'total'));
        $this->assertCount(3, $totalRows);
        $this->assertSame(['411', 'Total du compte 411', '', '', '', '', 80000, 50000, 30000, 0], $totalRows[0]['cells']);
        $this->assertSame(['', 'Total général', '', '', '', '', 130000, 130000, '', ''], $ledger->getReturn());

        $balance = $reports->definition('balance', $filters)['rows'];
        $balanceRows = iterator_to_array($balance, false);
        $this->assertSame(['Classe 4', 'Total de la classe 4', 0, 0, 80000, 50000, 30000, 0], collect($balanceRows)->firstWhere(fn ($r) => $r['style'] === 'class' && $r['cells'][0] === 'Classe 4')['cells']);
        $this->assertSame(['', 'Total général', 0, 0, 130000, 130000, 80000, 80000], $balance->getReturn());
    }

    public function test_statements_filter_by_journal_period_currency_and_drafts(): void
    {
        $this->book('2026-02-03', 'VT', [['411', 80000, 0], ['706', 0, 80000]]);
        $this->book('2026-03-03', 'BQ', [['5211', 50000, 0], ['411', 0, 50000]]);
        $this->book('2026-03-04', 'BQ', [['5211', 5, 0], ['411', 0, 5]], 'EUR');
        $this->draftEntry('BQ', '2026-03-05');
        $reports = app(AccountingReports::class);

        $totalOf = fn (array $filters): array => $reports->balance(ReportFilters::fromArray($filters, 'XOF'))['total'];

        $this->assertSame(130000, $totalOf([])['md']);
        $this->assertSame(50000, $totalOf(['journal' => 'BQ'])['md']);
        $this->assertSame(80000, $totalOf(['to' => '2026-02-28'])['md']);
        $this->assertSame(5, $totalOf(['currency' => 'EUR'])['md']);
        $this->assertSame(130100, $totalOf(['include_drafts' => true])['md']);
    }

    // ---- Files -------------------------------------------------------------------------

    public function test_the_csv_export_has_a_bom_the_configured_separator_decimals_and_accents(): void
    {
        $this->actAs('admin');
        $this->book('2026-02-03', 'VT', [['411', 125050, 0], ['706', 0, 125050]], 'EUR', 'Cotisation de l’été; "Aïssatou"');
        $this->book('2026-02-04', 'VT', [['411', 4000, 0], ['706', 0, 4000]], 'XOF', 'Frais d’inscription — école');

        $csv = $this->download('journal', 'csv', ['currency' => 'EUR']);

        $this->assertStringStartsWith("\xEF\xBB\xBF", $csv);
        $lines = explode("\r\n", substr($csv, 3));
        $this->assertSame('Journal;N° de pièce;Date;Compte;Libellé du compte;Libellé;Référence;Débit;Crédit', $lines[0]);
        $this->assertSame('VT;VT-2026-000001;03/02/2026;411;Clients;"Cotisation de l’été; ""Aïssatou""";;1250,50;0,00', $lines[1]);
        $this->assertSame(';;;;;Total;;1250,50;1250,50', $lines[3]);
        $this->assertSame('', end($lines));

        $xof = $this->download('journal', 'csv', ['currency' => 'XOF']);
        $this->assertStringContainsString(';4000;0', $xof, 'XOF has no decimals');
        $this->assertStringContainsString('Frais d’inscription — école', $xof);

        app(AccountingSettings::class)->update(['csv_separator' => ',', 'csv_decimal' => '.', 'csv_date_format' => 'Y-m-d']);
        $dotted = $this->download('journal', 'csv', ['currency' => 'EUR']);
        $this->assertStringContainsString('VT,VT-2026-000001,2026-02-03,411,Clients,', $dotted);
        $this->assertStringContainsString(',1250.50,0.00', $dotted);
    }

    public function test_the_entries_csv_has_the_fec_like_layout(): void
    {
        $this->actAs('admin');
        $this->book('2026-02-03', 'MM', [['5511', 5000, 0], ['411', 0, 5000]], 'XOF', 'Paiement Wave P1', 'P1');

        $lines = explode("\r\n", substr($this->download('entries', 'csv'), 3));

        $this->assertSame('JournalCode;JournalLib;EcritureNum;EcritureDate;CompteNum;CompteLib;PieceRef;PieceDate;EcritureLib;Debit;Credit;Devise', $lines[0]);
        $this->assertSame('MM;Journal de mobile money;1;20260203;5511;Monnaie électronique : Wave;P1;20260203;Paiement Wave P1;5000;0;XOF', $lines[1]);
        $this->assertSame('MM;Journal de mobile money;1;20260203;411;Clients;P1;20260203;Paiement Wave P1;0;5000;XOF', $lines[2]);
    }

    public function test_a_text_that_looks_like_a_formula_is_neutralised_in_the_csv(): void
    {
        $this->actAs('admin');
        $this->book('2026-02-03', 'OD', [['411', 100, 0], ['706', 0, 100]], 'XOF', '=HYPERLINK("x")');

        $this->assertStringContainsString("\"'=HYPERLINK(\"\"x\"\")\"", $this->download('journal', 'csv'));
    }

    public function test_the_pdf_exports_are_generated_for_the_three_statements(): void
    {
        $this->actAs('admin');
        $this->book('2026-02-03', 'VT', [['411', 80000, 0], ['706', 0, 80000]], 'XOF', 'Cotisation été — Aïssatou');

        foreach (['journal', 'ledger', 'balance'] as $report) {
            $pdf = $this->download($report, 'pdf');
            $this->assertStringStartsWith('%PDF', $pdf, $report);
            $this->assertGreaterThan(1500, strlen($pdf));
        }
    }

    public function test_an_export_link_is_signed_short_lived_single_use_and_tied_to_an_administrator(): void
    {
        $this->actAs('admin');
        $this->book('2026-02-03', 'VT', [['411', 80000, 0], ['706', 0, 80000]]);

        $url = $this->send($this->device, 'POST', $this->url('exports/link'), ['report' => 'balance', 'format' => 'csv'])->assertOk()->json('data.url');
        $this->assertStringContainsString('signature=', $url);
        $path = substr($url, strpos($url, '/api/'));

        $this->get(str_replace('signature=', 'signature=x', $path))->assertStatus(403);
        $this->get($path)->assertOk();
        $this->get($path)->assertNotFound();

        $other = $this->send($this->device, 'POST', $this->url('exports/link'), ['report' => 'balance', 'format' => 'csv'])->json('data.url');
        $expired = substr($other, strpos($other, '/api/'));
        Carbon::setTestNow(Carbon::now()->addMinutes(3));
        $this->get($expired)->assertStatus(403);
    }

    // ---- Studio API and gates ------------------------------------------------------------

    public function test_entries_can_be_listed_created_validated_and_reversed_through_the_api(): void
    {
        $this->actAs('admin');
        $body = ['journal' => 'OD', 'entry_date' => '2026-06-10', 'label' => 'Régularisation', 'currency' => 'XOF', 'lines' => [
            ['account' => '658', 'debit' => 2500], ['account' => '5211', 'credit' => 2500],
        ]];

        $id = $this->send($this->device, 'POST', $this->url('entries'), $body)->assertCreated()->assertJsonPath('data.status', 'draft')->assertJsonPath('data.total', 2500)->json('data.id');
        $this->send($this->device, 'POST', $this->url('entries'), ['lines' => [['account' => '658', 'debit' => 1], ['account' => '5211', 'credit' => 2]]] + $body)->assertStatus(422)->assertJsonPath('code', 'unbalanced');

        $this->send($this->device, 'GET', $this->url('entries?status=draft&journal=OD&q=r%C3%A9gul&account=658'))->assertOk()->assertJsonPath('data.meta.total', 1);
        $this->send($this->device, 'POST', $this->url("entries/{$id}/validate"))->assertOk()->assertJsonPath('data.status', 'validated')->assertJsonPath('data.reference', 'OD-2026-000001');
        $this->send($this->device, 'DELETE', $this->url("entries/{$id}"))->assertStatus(422)->assertJsonPath('code', 'already_validated');

        $reversal = $this->send($this->device, 'POST', $this->url("entries/{$id}/reverse"), ['entry_date' => '2026-06-12'])->assertCreated()
            ->assertJsonPath('data.lines.0.credit', 2500)->assertJsonPath('data.reverses_entry_id', $id)->json('data.id');
        $this->assertGreaterThan($id, $reversal);
        $this->send($this->device, 'POST', $this->url("entries/{$id}/reverse"))->assertStatus(422)->assertJsonPath('code', 'already_reversed');
        $this->send($this->device, 'GET', $this->url("entries/{$id}"))->assertJsonPath('data.reversed_by', $reversal);

        $draft = $this->send($this->device, 'POST', $this->url('entries'), $body)->json('data.id');
        $this->send($this->device, 'DELETE', $this->url("entries/{$draft}"))->assertOk();
    }

    public function test_the_chart_and_the_journals_can_be_extended_renamed_and_deactivated(): void
    {
        $this->actAs('admin');

        $this->send($this->device, 'POST', $this->url('accounts'), ['number' => '70A', 'label' => 'x'])->assertStatus(422)->assertJsonValidationErrors('number');
        $this->send($this->device, 'POST', $this->url('accounts'), ['number' => '0701', 'label' => 'x'])->assertStatus(422);
        $this->send($this->device, 'POST', $this->url('accounts'), ['number' => '706', 'label' => 'x'])->assertStatus(422);

        $id = $this->send($this->device, 'POST', $this->url('accounts'), ['number' => '7061', 'label' => 'Frais de scolarité', 'label_en' => 'Tuition'])
            ->assertCreated()->assertJsonPath('data.class', 7)->assertJsonPath('data.type', 'revenue')->json('data.id');
        $this->send($this->device, 'PUT', $this->url("accounts/{$id}"), ['label' => 'Scolarité', 'active' => false, 'number' => '9'])->assertOk()->assertJsonPath('data.label', 'Scolarité')->assertJsonPath('data.number', '7061')->assertJsonPath('data.active', false);
        $this->send($this->device, 'GET', $this->url('accounts?q=scolarit&class=7&active=0'))->assertJsonCount(1, 'data.items');

        $this->send($this->device, 'POST', $this->url('journals'), ['code' => 'ÉC', 'label' => 'x', 'type' => 'misc'])->assertStatus(422);
        $journal = $this->send($this->device, 'POST', $this->url('journals'), ['code' => 'SC', 'label' => 'Scolarité', 'type' => 'sales'])->assertCreated()->json('data.id');
        $this->send($this->device, 'PUT', $this->url("journals/{$journal}"), ['active' => false])->assertOk()->assertJsonPath('data.active', false);
        $this->expectRefusal(AccountingException::INVALID_JOURNAL, fn () => $this->draftEntry('SC', '2026-06-01'));
    }

    public function test_settings_are_validated_and_the_payment_mapping_is_editable(): void
    {
        $this->actAs('admin');

        $this->send($this->device, 'PUT', $this->url('settings'), ['csv_separator' => 'x'])->assertStatus(422);
        $this->send($this->device, 'PUT', $this->url('settings'), ['payments' => ['treasury' => ['wave' => '999999']]])->assertStatus(422);
        $this->send($this->device, 'PUT', $this->url('settings'), ['payments' => ['treasury' => ['paypal' => '5511']]])->assertStatus(422);
        $this->send($this->device, 'PUT', $this->url('settings'), ['csv_separator' => ',', 'payments' => ['treasury' => ['wave' => '5211'], 'credit_account' => '706']])->assertOk()
            ->assertJsonPath('data.settings.csv_separator', ',')->assertJsonPath('data.settings.payments.treasury.wave', '5211')->assertJsonPath('data.settings.payments.treasury.orange_money', '5512')
            ->assertJsonPath('data.settings.payments.credit_account', '706');

        $this->send($this->device, 'GET', $this->url('meta'))->assertOk()->assertJsonPath('data.currencies.XOF', 0);
        $this->send($this->device, 'GET', $this->url('rules'))->assertOk()->assertJsonStructure(['data' => ['settings', 'modules', 'module_rules']]);
        $this->send($this->device, 'GET', $this->url('periods'))->assertOk()->assertJsonCount(12, 'data.years.0.periods');
    }

    public function test_every_accounting_endpoint_is_for_administrators_only(): void
    {
        $this->actAs('user');
        $routes = [
            ['GET', 'meta'], ['GET', 'entries'], ['POST', 'entries'], ['GET', 'entries/1'], ['DELETE', 'entries/1'], ['POST', 'entries/1/validate'], ['POST', 'entries/1/reverse'],
            ['GET', 'accounts'], ['POST', 'accounts'], ['PUT', 'accounts/1'], ['GET', 'journals'], ['POST', 'journals'], ['PUT', 'journals/1'],
            ['GET', 'rules'], ['PUT', 'settings'], ['POST', 'rules/modules'], ['PUT', 'rules/modules/1'], ['DELETE', 'rules/modules/1'],
            ['POST', 'rules/modules/1/preview'], ['POST', 'rules/modules/1/generate'], ['GET', 'periods'], ['POST', 'periods/1/close'], ['POST', 'exports/link'],
        ];

        foreach ($routes as [$method, $path]) {
            $this->send($this->device, $method, $this->url($path), ['report' => 'balance', 'format' => 'csv'])->assertForbidden();
        }

        $guest = ['jar' => []];
        $this->send($guest, 'GET', $this->url('entries'))->assertUnauthorized();
        $this->get('/api/accounting/exports/download?report=balance&format=csv')->assertStatus(403);
    }

    public function test_validate_reverse_and_close_need_a_recent_authentication_and_the_actions_are_audited(): void
    {
        $guarded = collect(app('router')->getRoutes()->getRoutes())->filter(fn ($r): bool => str_starts_with((string) $r->getName(), 'studio.accounting.'))
            ->filter(fn ($r): bool => in_array('auth.reauth', $r->gatherMiddleware(), true))->map(fn ($r): string => (string) $r->getName())->sort()->values()->all();

        $this->assertSame(['studio.accounting.entries.reverse', 'studio.accounting.entries.validate', 'studio.accounting.periods.close'], $guarded);

        $admin = $this->actAs('admin');
        $id = $this->send($this->device, 'POST', $this->url('entries'), ['journal' => 'OD', 'entry_date' => '2026-06-10', 'label' => 'x', 'currency' => 'XOF', 'lines' => [['account' => '658', 'debit' => 5], ['account' => '5211', 'credit' => 5]]])->json('data.id');
        $this->send($this->device, 'POST', $this->url("entries/{$id}/validate"))->assertOk();

        $this->assertDatabaseHas('activity_log', ['log_name' => 'studio', 'event' => 'accounting.entry_validated', 'causer_id' => $admin->id]);
        $this->assertDatabaseHas('activity_log', ['log_name' => 'studio', 'event' => 'accounting.entry_created']);
    }

    public function test_the_accounting_brick_is_admin_only_hides_its_menu_and_answers_404_when_off(): void
    {
        $this->assertSame('accounting', PlatformFeatures::brickOfMenu('studio-accounting'));
        $this->assertTrue(PlatformFeatures::isAdminOnly('accounting'));
        $this->assertSame(['admins', 'off'], PlatformFeatures::statesOf('accounting'));

        $this->actAs('admin');
        $this->send($this->device, 'GET', $this->url('entries'))->assertOk();

        PlatformSetting::query()->updateOrCreate(['key' => 'feature_accounting'], ['value' => json_encode('off')]);
        app(PlatformSettings::class)->flush();
        app()->forgetInstance(PlatformFeatures::class);

        $this->send($this->device, 'GET', $this->url('entries'))->assertNotFound();

        $payment = $this->payment();
        event(PaymentStatusChanged::for($payment, 'pending'));
        $this->assertSame(0, Entry::query()->count(), 'nothing is booked while the brick is off');
    }

    public function test_the_accounting_tables_are_not_reachable_by_anon_or_authenticated(): void
    {
        $user = $this->makeUser('user');

        foreach (['accounting_entries', 'accounting_entry_lines', 'accounting_accounts', 'accounting_settings'] as $table) {
            foreach (['authenticated', 'anon'] as $role) {
                try {
                    $role === 'authenticated' ? Rls::asUser($user, fn () => DB::table($table)->count()) : Rls::asAnonymous(fn () => DB::table($table)->count());
                    $this->fail("{$table} must not be readable by {$role}.");
                } catch (QueryException $e) {
                    $this->assertStringContainsString('permission denied', $e->getMessage());
                }
            }
        }
    }

    // ---- Helpers -------------------------------------------------------------------------

    private function today(): string
    {
        return Carbon::now()->timezone((string) config('app.timezone', 'UTC'))->toDateString();
    }

    private function url(string $path): string
    {
        return '/api/studio/accounting/'.$path;
    }

    private function actAs(string $role): User
    {
        $user = $this->makeUser($role);
        $this->device = $this->browserLogin($user);

        return $user;
    }

    /**
     * Asks for the signed link, follows it and returns the file.
     *
     * @param  array<string, mixed>  $filters
     */
    private function download(string $report, string $format, array $filters = []): string
    {
        $url = $this->send($this->device, 'POST', $this->url('exports/link'), ['report' => $report, 'format' => $format] + $filters)->assertOk()->json('data.url');
        $response = $this->get(substr($url, strpos($url, '/api/')));
        $response->assertOk();

        return $response instanceof TestResponse && $response->baseResponse instanceof StreamedResponse ? $response->streamedContent() : (string) $response->getContent();
    }

    private function assertRefused(callable $action, ?string $message = null): void
    {
        try {
            DB::transaction($action);
            $this->fail('The database should have refused it.');
        } catch (QueryException $e) {
            if ($message !== null) {
                $this->assertStringContainsString($message, $e->getMessage());
            }
            $this->assertTrue(true);
        }
    }

    private function expectRefusal(string $reason, callable $action): void
    {
        try {
            $action();
            $this->fail("Expected the refusal {$reason}.");
        } catch (AccountingException $e) {
            $this->assertSame($reason, $e->reason);
        }
    }

    /**
     * @param  list<array{0: string, 1: int, 2: int}>  $lines
     */
    private function book(string $date, string $journal, array $lines, string $currency = 'XOF', string $label = 'Écriture de test', ?string $piece = null): Entry
    {
        return app(EntryService::class)->create(
            ['journal' => $journal, 'date' => Carbon::parse($date), 'label' => $label, 'currency' => $currency, 'piece_ref' => $piece],
            array_map(fn (array $l): array => ['account' => $l[0], 'debit' => $l[1], 'credit' => $l[2]], $lines),
            null,
            true,
        );
    }

    private function draftEntry(string $journal = 'OD', string $date = '2026-06-01'): Entry
    {
        return app(EntryService::class)->create(
            ['journal' => $journal, 'date' => Carbon::parse($date), 'label' => 'Brouillon', 'currency' => 'XOF'],
            [['account' => '658', 'debit' => 100, 'credit' => 0], ['account' => '5211', 'debit' => 0, 'credit' => 100]],
        );
    }

    private function validatedEntry(string $journal = 'OD', string $date = '2026-06-01'): Entry
    {
        return app(EntryService::class)->validate($this->draftEntry($journal, $date), null);
    }

    private function rawEntry(string $date = '2026-06-01'): int
    {
        $calendar = app(FiscalCalendar::class);

        return (int) DB::table('accounting_entries')->insertGetId([
            'journal_id' => Journal::query()->where('code', 'OD')->value('id'),
            'fiscal_year_id' => $calendar->fiscalYearFor(Carbon::parse($date))->id,
            'entry_date' => $date,
            'label' => 'Brut',
            'currency' => 'XOF',
            'status' => 'draft',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function rawLine(int $entry, int $no, string $account, int $debit, int $credit): void
    {
        DB::table('accounting_entry_lines')->insert([
            'entry_id' => $entry, 'line_no' => $no, 'account_id' => Account::query()->where('number', $account)->value('id'),
            'debit' => $debit, 'credit' => $credit, 'currency' => 'XOF',
        ]);
    }

    /**
     * @param  array{debit: int, credit: int}  $first
     * @param  array{debit: int, credit: int}  $second
     */
    private function rawDraft(array $first, array $second): int
    {
        $id = $this->rawEntry();
        $this->rawLine($id, 1, '5511', $first['debit'], $first['credit']);
        $this->rawLine($id, 2, '706', $second['debit'], $second['credit']);

        return $id;
    }

    /**
     * @param  array<string, mixed>  $attrs
     */
    private function payment(array $attrs = []): Payment
    {
        $user = $this->makeUser('user');

        return Payment::create($attrs + [
            'user_id' => $user->id,
            'provider' => 'wave',
            'status' => Payment::SUCCEEDED,
            'amount' => 5000,
            'currency' => 'XOF',
            'idempotency_key' => 'k-'.Str::random(20),
            'request_hash' => hash('sha256', Str::random(10)),
            'reference' => 'P'.strtoupper(Str::random(15)),
            'provider_reference' => 'cos-'.Str::random(10),
            'paid_at' => Carbon::now(),
        ]);
    }

    private function module(): Module
    {
        $field = fn (string $key, string $type, int $order, array $extra = []): array => $extra + ['key' => $key, 'label' => ucfirst($key), 'type' => $type, 'required' => false, 'showInTable' => true, 'order' => $order];

        return Module::query()->firstOrCreate(['slug' => 'factures'], [
            'label' => 'Factures',
            'fields' => [
                $field('date_facture', 'date', 1), $field('montant', 'number', 2), $field('statut', 'text', 3), $field('numero', 'text', 4),
                $field('client', 'text', 5), $field('compte', 'text', 6),
            ],
        ]);
    }

    /**
     * @param  array<string, mixed>  $override
     * @return array<string, mixed>
     */
    private function mappingConfig(array $override = []): array
    {
        return $override + [
            'journal' => 'VT',
            'date_field' => 'date_facture',
            'amount_field' => 'montant',
            'label_template' => 'Facture {numero} — {client}',
            'piece_field' => 'numero',
            'debit' => ['account' => '411'],
            'credit' => ['account' => '706'],
            'condition' => ['field' => 'statut', 'value' => 'validée'],
            'currency' => 'XOF',
        ];
    }

    /**
     * @param  array<string, mixed>  $override
     * @return array{0: ModuleRule}
     */
    private function moduleRule(array $override = []): array
    {
        $module = $this->module();
        $config = app(ModuleRulePoster::class)->validateConfig($module, $this->mappingConfig($override));

        return [ModuleRule::query()->create(['module_id' => $module->id, 'name' => 'Factures', 'config' => $config, 'active' => true])->load('module')];
    }

    /**
     * @param  list<array{0: string, 1: int|float, 2: string, 3?: string}>  $rows  date, amount, status, account
     */
    private function records(array $rows): void
    {
        $module = $this->module();

        foreach ($rows as $i => $row) {
            ModuleRecord::query()->create(['module_id' => $module->id, 'data' => [
                'date_facture' => $row[0], 'montant' => $row[1], 'statut' => $row[2], 'numero' => 'F-'.str_pad((string) (ModuleRecord::query()->count() + 1), 3, '0', STR_PAD_LEFT),
                'client' => 'Société Été', 'compte' => $row[3] ?? '411',
            ]]);
        }
    }
}
