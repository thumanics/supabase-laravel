<?php

namespace App\Http\Requests;

use App\Models\AssetMetric;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Validation\Rule;
use Orion\Http\Requests\Request;

/**
 * Manual entry of a single measurement (the Orion `asset-metrics` resource).
 *
 * The bounds a metric declares in config/assets.php are enforced here as well
 * as in the CSV importer: a hand-typed availability of 130% must be refused by
 * the same rule that refuses it in a file.
 */
class AssetMetricRequest extends Request
{
    /**
     * @return array<string, array<int, mixed>>
     */
    public function storeRules(): array
    {
        return [
            'asset_id' => ['required', 'integer', 'exists:assets,id'],
            'metric' => ['required', 'string', Rule::in(AssetMetric::availableMetrics())],
            'measured_on' => ['required', 'date', 'before_or_equal:'.AssetMetric::latestAcceptableDate()],
            'value' => ['required', 'numeric'],
            'unit' => ['nullable', 'string', 'max:50'],
            'source' => ['nullable', 'string', Rule::in((array) config('assets.sources', []))],
        ];
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    public function updateRules(): array
    {
        return [
            'asset_id' => ['sometimes', 'required', 'integer', 'exists:assets,id'],
            'metric' => ['sometimes', 'required', 'string', Rule::in(AssetMetric::availableMetrics())],
            'measured_on' => ['sometimes', 'required', 'date', 'before_or_equal:'.AssetMetric::latestAcceptableDate()],
            'value' => ['sometimes', 'required', 'numeric'],
            'unit' => ['nullable', 'string', 'max:50'],
            'source' => ['sometimes', 'required', 'string', Rule::in((array) config('assets.sources', []))],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function commonMessages(): array
    {
        return [
            'metric.in' => 'Unknown metric. Declare it in config/assets.php first.',
            'source.in' => 'Unknown source.',
            'value.numeric' => 'The measured value must be a number.',
            'measured_on.before_or_equal' => 'A measurement cannot be dated in the future: check the year.',
        ];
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

                $this->assertWithinMetricBounds($validator);
                $this->assertDayNotAlreadyReported($validator);
            },
        ];
    }

    private function assertWithinMetricBounds(Validator $validator): void
    {
        $metric = $this->input('metric');

        if (! is_string($metric) || ! $this->has('value')) {
            return;
        }

        $definition = AssetMetric::definitionFor($metric);
        $value = (float) $this->input('value');

        if ($definition === null) {
            return;
        }

        if (isset($definition['min']) && $value < (float) $definition['min']) {
            $validator->errors()->add('value', "The value must be at least {$definition['min']} for [{$metric}].");
        }

        if (isset($definition['max']) && $value > (float) $definition['max']) {
            $validator->errors()->add('value', "The value must not exceed {$definition['max']} for [{$metric}].");
        }
    }

    /**
     * Mirrors the UNIQUE (asset_id, metric, measured_on) so a duplicate day
     * comes back as a 422 the UI can render, not as a driver-level integrity
     * error.
     */
    private function assertDayNotAlreadyReported(Validator $validator): void
    {
        if (! $this->filled(['asset_id', 'metric', 'measured_on'])) {
            return;
        }

        $query = AssetMetric::query()
            ->where('asset_id', $this->input('asset_id'))
            ->where('metric', $this->input('metric'))
            ->whereDate('measured_on', $this->date('measured_on'));

        $current = $this->route('asset_metric');

        if ($current !== null) {
            $query->whereKeyNot($current instanceof AssetMetric ? $current->getKey() : $current);
        }

        if ($query->exists()) {
            $validator->errors()->add(
                'measured_on',
                'This asset already reports this metric for this day. Update the existing measurement instead.'
            );
        }
    }
}
