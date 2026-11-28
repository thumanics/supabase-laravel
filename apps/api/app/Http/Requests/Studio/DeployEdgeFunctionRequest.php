<?php

declare(strict_types=1);

namespace App\Http\Requests\Studio;

use App\Models\EdgeFunction;
use App\Services\EdgeFunctions\EdgeFunctionStore;
use Closure;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

/**
 * POST /api/studio/edge-functions and POST /api/cli/v1/functions
 * {slug, name?, verify_jwt?, entrypoint?, files: [{path, content}]}
 *
 * Creates the function or deploys its next version. `slug`: letters,
 * digits, `-` and `_`, not starting with `_` (a shared folder for the
 * Supabase CLI) and never `main` (the router of the runtime). Every path is
 * relative and made of plain names, with a text extension; `entrypoint`
 * (default: the current one, else index.ts) is one of the files. The files
 * are read from the raw JSON body: the global TrimStrings middleware would
 * otherwise change the code (indentation, final newline).
 */
class DeployEdgeFunctionRequest extends FormRequest
{
    public function authorize(): bool
    {
        return (bool) $this->user()?->hasRole('admin');
    }

    protected function prepareForValidation(): void
    {
        $raw = json_decode((string) $this->getContent(), true);

        if (is_array($raw) && array_key_exists('files', $raw)) {
            $this->merge(['files' => $raw['files']]);
        }
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'slug' => ['required', 'string', 'max:63', static function (string $attribute, mixed $value, Closure $fail): void {
                $slug = (string) $value;
                if (in_array(strtolower($slug), EdgeFunction::RESERVED, true)) {
                    $fail(__('edge_functions.reserved'));
                } elseif (preg_match(EdgeFunction::SLUG_PATTERN, $slug) !== 1) {
                    $fail(__('edge_functions.slug'));
                }
            }],
            'name' => ['nullable', 'string', 'max:120'],
            'verify_jwt' => ['sometimes', 'boolean'],
            'entrypoint' => ['nullable', 'string', 'max:255'],
            'files' => ['required', 'array', 'list', 'min:1', 'max:'.max(1, (int) config('functions.max_files', 50))],
            'files.*' => ['array:path,content'],
            'files.*.path' => ['required', 'string', 'max:255'],
            'files.*.content' => ['present', 'nullable', 'string'],
        ];
    }

    /**
     * @return list<Closure(Validator): void>
     */
    public function after(): array
    {
        return [
            function (Validator $validator): void {
                if ($validator->errors()->isNotEmpty()) {
                    return;
                }

                $extensions = (array) config('functions.extensions', []);
                $seen = [];
                foreach (array_column((array) $this->input('files', []), 'path') as $path) {
                    $path = (string) $path;
                    $lower = strtolower($path);
                    if (isset($seen[$lower])) {
                        $validator->errors()->add('files', __('edge_functions.duplicate', ['path' => $path]));
                    }
                    $seen[$lower] = true;

                    if (! EdgeFunctionStore::safePath($path)) {
                        $validator->errors()->add('files', __('edge_functions.path', ['path' => $path]));
                    } elseif (! in_array(strtolower(pathinfo($path, PATHINFO_EXTENSION)), $extensions, true)) {
                        $validator->errors()->add('files', __('edge_functions.extension', ['path' => $path]));
                    }
                }

                $max = (int) config('functions.max_bytes', 2 * 1024 * 1024);
                if (array_sum(array_map('strlen', $this->files())) > $max) {
                    $validator->errors()->add('files', __('edge_functions.too_large', ['max' => $max]));
                }

                $entrypoint = $this->entrypoint();
                if (! array_key_exists($entrypoint, $this->files())) {
                    $validator->errors()->add('entrypoint', __('edge_functions.entrypoint', ['path' => $entrypoint]));
                }
            },
        ];
    }

    public function slug(): string
    {
        return (string) $this->input('slug');
    }

    /**
     * The files as sent: path => content (the last one wins for a path given twice).
     *
     * @return array<string, string>
     */
    public function files(): array
    {
        $files = [];
        foreach ((array) $this->input('files', []) as $file) {
            if (is_array($file) && is_string($file['path'] ?? null)) {
                $files[$file['path']] = is_string($file['content'] ?? null) ? $file['content'] : '';
            }
        }

        return $files;
    }

    /**
     * The entry point of the deployment: the one given, else the current one, else index.ts.
     */
    public function entrypoint(): string
    {
        $given = trim((string) $this->input('entrypoint', ''));

        if ($given !== '') {
            return $given;
        }

        return (string) (EdgeFunction::query()->where('slug', $this->slug())->value('entrypoint') ?? 'index.ts');
    }

    /**
     * @return array{name: ?string, verify_jwt: ?bool, entrypoint: string}
     */
    public function settings(): array
    {
        return [
            'name' => $this->filled('name') ? (string) $this->input('name') : null,
            'verify_jwt' => $this->has('verify_jwt') ? $this->boolean('verify_jwt') : null,
            'entrypoint' => $this->entrypoint(),
        ];
    }
}
