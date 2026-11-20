<?php

declare(strict_types=1);

namespace App\Services\Mail;

use App\Models\EmailTemplate;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Support\Facades\Log;
use SupabaseLaravel\Auth\Contracts\MailTemplateRenderer;
use Throwable;

/**
 * Draws every e-mail of the platform from its template: the override stored
 * for the key and the recipient's locale, else the built-in default. An
 * override that fails to render is logged (warning) and the default is sent
 * instead: a broken mail never leaves.
 *
 * Locale of a mail: the one given, else the recipient's (user preference),
 * else the application's, else fr; only fr / en / pt exist.
 */
class MailTemplates implements MailTemplateRenderer
{
    public function __construct(
        private readonly TemplateCatalogue $catalogue,
        private readonly TemplateLanguage $language,
        private readonly MailLayout $layout,
    ) {}

    public function catalogue(): TemplateCatalogue
    {
        return $this->catalogue;
    }

    public function layout(): MailLayout
    {
        return $this->layout;
    }

    public function message(string $key, object $notifiable, array $variables): ?MailMessage
    {
        if (! $this->catalogue->has($key)) {
            return null;
        }

        return $this->render($key, null, $variables, $notifiable)->toMailMessage();
    }

    /**
     * @param  array<string, scalar|null>  $variables
     */
    public function render(string $key, ?string $locale = null, array $variables = [], ?object $notifiable = null): RenderedMail
    {
        $locale = $this->locale($locale, $notifiable);
        $data = $this->data($key, $variables, $notifiable);
        $override = $this->override($key, $locale);

        if ($override !== null) {
            try {
                return $this->build($key, $locale, $override->subject, (string) $override->preheader, $override->body, $data, true);
            } catch (Throwable $e) {
                Log::warning('E-mail template override failed to render, the default is used.', ['key' => $key, 'locale' => $locale, 'error' => $e->getMessage()]);
            }
        }

        $default = $this->catalogue->default($key, $locale);

        return $this->build($key, $locale, $default['subject'], $default['preheader'], $default['body'], $data, false);
    }

    /**
     * Renders a draft (preview, test send) with the sample data: the errors are
     * thrown (TemplateException), nothing falls back.
     *
     * @param  array<string, scalar|null>  $variables
     */
    public function renderDraft(string $key, string $locale, string $subject, string $preheader, string $body, array $variables = []): RenderedMail
    {
        $data = array_merge($this->catalogue->samples($key), array_map('strval', $variables));

        return $this->build($key, $locale, $subject, $preheader, $body, $data, true);
    }

    /**
     * The problems of a draft per field, empty when it can be saved.
     *
     * @return array<string, list<string>>
     */
    public function validate(string $key, string $subject, string $preheader, string $body): array
    {
        $variables = $this->catalogue->variables($key);

        $errors = array_filter([
            'subject' => $this->language->check($subject, $variables, true),
            'preheader' => $this->language->check($preheader, $variables, true),
            'body' => $this->language->check($body, $variables),
        ]);

        if ($errors === []) {
            try {
                $this->renderDraft($key, 'fr', $subject, $preheader, $body);
            } catch (TemplateException $e) {
                $errors['body'] = $e->errors();
            }
        }

        return $errors;
    }

    public function locale(?string $given, ?object $notifiable = null): string
    {
        $candidates = [$given];
        if ($notifiable !== null && method_exists($notifiable, 'getLocale')) {
            try {
                $candidates[] = $notifiable->getLocale();
            } catch (Throwable) {
            }
        }
        $candidates[] = app()->getLocale();
        $candidates[] = 'fr';

        foreach ($candidates as $candidate) {
            if (is_string($candidate) && in_array(strtolower(substr($candidate, 0, 2)), TemplateCatalogue::LOCALES, true)) {
                return strtolower(substr($candidate, 0, 2));
            }
        }

        return 'fr';
    }

    private function override(string $key, string $locale): ?EmailTemplate
    {
        try {
            return EmailTemplate::query()->where('key', $key)->where('locale', $locale)->first();
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * @param  array<string, scalar|null>  $variables
     * @return array<string, string>
     */
    private function data(string $key, array $variables, ?object $notifiable): array
    {
        $site = $this->layout->site();
        $data = [
            'site.name' => $site['name'],
            'site.url' => $site['url'],
            'site.support_email' => $site['support_email'],
        ];

        if ($notifiable !== null) {
            $first = trim((string) ($notifiable->first_name ?? ''));
            $last = trim((string) ($notifiable->last_name ?? ''));
            $name = trim($first.' '.$last);
            $data['user.name'] = $name !== '' ? $name : (string) ($notifiable->name ?? '');
            $data['user.email'] = (string) ($notifiable->email ?? '');
        }

        foreach ($variables as $name => $value) {
            $data[$name] = (string) $value;
        }

        return array_intersect_key($data, $this->catalogue->variables($key));
    }

    /**
     * @param  array<string, string>  $data
     */
    private function build(string $key, string $locale, string $subject, string $preheader, string $body, array $data, bool $custom): RenderedMail
    {
        $variables = $this->catalogue->variables($key);
        $accent = $this->layout->options()['accent_color'];

        $subjectText = $this->language->renderPlain($subject, $variables, $data);
        if ($subjectText === '') {
            throw new TemplateException(['The subject is empty.']);
        }
        $preheaderText = $this->language->renderPlain($preheader, $variables, $data);
        $rendered = $this->language->renderBody($body, $variables, $data, $accent);

        if (trim(strip_tags($rendered['html'])) === '' && ! str_contains($rendered['html'], 'mail-button')) {
            throw new TemplateException(['The body is empty.']);
        }

        return new RenderedMail(
            $subjectText,
            $this->layout->html($subjectText, $preheaderText, $rendered['html'], $locale),
            $this->layout->text((new HtmlToText)->convert($rendered['text_html']), $locale),
            $locale,
            $custom,
        );
    }
}
