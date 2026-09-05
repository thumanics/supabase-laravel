<?php

namespace App\Http\Requests;

use App\Models\Portfolio;
use App\Models\PortfolioReport;
use App\Services\Reports\ReportPeriod;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use InvalidArgumentException;

/**
 * Guards the only door that creates a report:
 * POST /api/portfolios/{portfolio:slug}/reports.
 *
 * Three refusals, in this order:
 *   403 the caller is not an administrator;
 *   404 the `{portfolio}` segment names nothing;
 *   422 the period is not finished yet, or the portfolio holds no asset — a
 *       report on nothing is not an empty report, it is a mistake, and handing
 *       one to an investor is worse than refusing to make it.
 */
class PortfolioReportRequest extends FormRequest
{
    private ?ReportPeriod $resolvedPeriod = null;

    public function authorize(): bool
    {
        return $this->user()?->can('generate', PortfolioReport::class) === true;
    }

    public function targetPortfolio(): ?Portfolio
    {
        $portfolio = $this->route('portfolio');

        return $portfolio instanceof Portfolio ? $portfolio : null;
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        return [
            'period' => ['required', 'string', Rule::in((array) config('assets.reports.periods', []))],
            'reference_date' => ['nullable', 'date', 'before_or_equal:today'],
            'period_start' => ['required_if:period,custom', 'nullable', 'date'],
            'period_end' => ['required_if:period,custom', 'nullable', 'date', 'after_or_equal:period_start'],
            'title' => ['nullable', 'string', 'max:255'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'period.required' => 'A report period is required.',
            'period.in' => 'Unknown report period. Declare it in config/assets.php first.',
            'reference_date.before_or_equal' => 'The reference date cannot be in the future.',
            'period_start.required_if' => 'A custom period needs a start date.',
            'period_end.required_if' => 'A custom period needs an end date.',
            'period_end.after_or_equal' => 'The end of the period cannot precede its start.',
        ];
    }

    /**
     * The bounds the report will cover. Derived once, then reused by the
     * controller so the validated period and the stored one can never drift.
     */
    public function reportPeriod(): ReportPeriod
    {
        if ($this->resolvedPeriod === null) {
            $this->resolvedPeriod = ReportPeriod::derive(
                (string) $this->input('period'),
                $this->filled('reference_date') ? (string) $this->input('reference_date') : null,
                $this->filled('period_start') ? (string) $this->input('period_start') : null,
                $this->filled('period_end') ? (string) $this->input('period_end') : null,
            );
        }

        return $this->resolvedPeriod;
    }

    /**
     * @return array<int, callable>
     */
    public function after(): array
    {
        return [
            function (Validator $validator): void {
                if ($validator->errors()->isNotEmpty()) {
                    return;
                }

                $portfolio = $this->targetPortfolio();

                if ($portfolio === null) {
                    abort(404, 'Unknown portfolio.');
                }

                try {
                    $period = $this->reportPeriod();
                } catch (InvalidArgumentException $exception) {
                    $validator->errors()->add('period', $exception->getMessage());

                    return;
                }

                if ($period->isInTheFuture()) {
                    $validator->errors()->add(
                        'period',
                        'The period ends on '.$period->endDate().', which is in the future: a report covers a period that is over.'
                    );
                }

                if ($portfolio->assets()->count() === 0) {
                    $validator->errors()->add(
                        'portfolio',
                        "Portfolio [{$portfolio->name}] holds no asset: there is nothing to report on."
                    );
                }
            },
        ];
    }
}
