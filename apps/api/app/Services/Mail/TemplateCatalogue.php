<?php

declare(strict_types=1);

namespace App\Services\Mail;

/**
 * The built-in templates: one file per key in resources/mail-templates (group,
 * declared variables with a sample, and the default subject / preheader / body
 * of each locale). A row of `email_templates` overrides a default; this is the
 * only place a default lives.
 *
 * @phpstan-import-type Variables from TemplateLanguage
 */
final class TemplateCatalogue
{
    public const LOCALES = ['fr', 'en', 'pt'];

    public const GROUPS = ['auth', 'account', 'ops'];

    /** @var array<string, array<string, mixed>>|null */
    private ?array $definitions = null;

    /**
     * @return list<string>
     */
    public function keys(): array
    {
        return array_keys($this->all());
    }

    public function has(string $key): bool
    {
        return isset($this->all()[$key]);
    }

    public function group(string $key): string
    {
        return (string) ($this->all()[$key]['group'] ?? 'account');
    }

    /**
     * Variables a template may use: its own, the site ones and (unless the
     * template has no recipient) the user ones.
     *
     * @return Variables
     */
    public function variables(string $key): array
    {
        $definition = $this->all()[$key] ?? ['variables' => [], 'user' => false];

        $variables = [
            'site.name' => ['type' => 'text', 'sample' => 'Acme'],
            'site.url' => ['type' => 'url', 'sample' => 'https://app.example.com'],
            'site.support_email' => ['type' => 'text', 'sample' => 'support@example.com'],
        ];

        if ($definition['user']) {
            $variables['user.name'] = ['type' => 'text', 'sample' => 'Awa Diallo'];
            $variables['user.email'] = ['type' => 'text', 'sample' => 'awa@example.com'];
        }

        foreach ($definition['variables'] as $name => [$type, $sample]) {
            $variables[$name] = ['type' => $type, 'sample' => $sample];
        }

        return $variables;
    }

    /**
     * @return array<string, string>
     */
    public function samples(string $key): array
    {
        return array_map(static fn (array $variable): string => $variable['sample'], $this->variables($key));
    }

    /**
     * @return array{subject: string, preheader: string, body: string}
     */
    public function default(string $key, string $locale): array
    {
        $defaults = $this->all()[$key]['defaults'] ?? [];
        $row = $defaults[$locale] ?? $defaults['fr'] ?? ['subject' => $key, 'preheader' => '', 'body' => ''];

        return ['subject' => (string) $row['subject'], 'preheader' => (string) ($row['preheader'] ?? ''), 'body' => (string) $row['body']];
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    private function all(): array
    {
        if ($this->definitions === null) {
            $this->definitions = [];
            $files = glob(resource_path('mail-templates/*.php')) ?: [];
            sort($files);
            foreach ($files as $file) {
                $this->definitions[basename($file, '.php')] = require $file;
            }
        }

        return $this->definitions;
    }
}
