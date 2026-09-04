<?php

namespace App\Http\Requests;

use App\Models\Asset;
use App\Models\MetricImport;
use App\Services\Metrics\AssetLocator;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Guards the only door into the measurement series that is not a hand-typed
 * form: POST /api/assets/{asset}/metrics/import.
 *
 * Three refusals, in this order:
 *   403 the caller is not an administrator;
 *   404 the `{asset}` segment names nothing;
 *   422 the asset is not in a status that reports measurements — a planned
 *       site has no production to declare, and accepting one would poison the
 *       "missing data" alerting the dashboards rely on.
 */
class MetricImportRequest extends FormRequest
{
    private ?Asset $targetAsset = null;

    private bool $assetResolved = false;

    public function authorize(): bool
    {
        return $this->user()?->can('import', MetricImport::class) === true;
    }

    public function targetAsset(): ?Asset
    {
        if (! $this->assetResolved) {
            $this->targetAsset = AssetLocator::find($this->route('asset'));
            $this->assetResolved = true;
        }

        return $this->targetAsset;
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        $maxKilobytes = (int) ceil(((int) config('assets.import.max_bytes', 5242880)) / 1024);

        return [
            'file' => [
                'required',
                'file',
                'extensions:csv,txt',
                'mimetypes:text/csv,text/plain,application/csv,application/vnd.ms-excel,application/octet-stream',
                'max:'.$maxKilobytes,
            ],
            'metric' => ['nullable', 'string', Rule::in(array_keys((array) config('assets.metrics', [])))],
            'unit' => ['nullable', 'string', 'max:50'],
            'source' => ['nullable', 'string', Rule::in((array) config('assets.sources', []))],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'file.required' => 'A measurement file is required.',
            'file.extensions' => 'The measurement file must be a .csv or .txt file.',
            'file.mimetypes' => 'The measurement file must be a delimited text file.',
            'file.max' => 'The measurement file is larger than the :max KB allowed.',
            'metric.in' => 'Unknown metric. Declare it in config/assets.php first.',
            'source.in' => 'Unknown source.',
        ];
    }

    /**
     * @return array<int, callable>
     */
    public function after(): array
    {
        return [
            function (Validator $validator): void {
                $asset = $this->targetAsset();

                if ($asset === null) {
                    abort(404, 'Unknown asset.');
                }

                $measuring = (array) config('assets.measuring_statuses', []);

                if (! in_array((string) $asset->status, $measuring, true)) {
                    $validator->errors()->add(
                        'asset',
                        "Asset [{$asset->name}] is [{$asset->status}] and does not report measurements. Expected one of: ".implode(', ', $measuring).'.'
                    );
                }
            },
        ];
    }
}
