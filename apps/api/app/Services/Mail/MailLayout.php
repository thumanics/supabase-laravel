<?php

declare(strict_types=1);

namespace App\Services\Mail;

use App\Http\Resources\AppSettingsResource;
use App\Models\EmailTemplate;
use App\Settings\AppSettings;
use Throwable;

/**
 * The one layout every template is drawn in: logo (settings, else
 * assets/img/logo/logo.png of the web app), site name, accent colour, footer.
 * Its options (accent colour, logo, footer text per locale) are stored as JSON
 * in the `_layout` row of email_templates.
 *
 * @phpstan-type Options array{accent_color: string, show_logo: bool, footer_text: array<string, string>}
 */
class MailLayout
{
    public const DEFAULT_ACCENT = '#4f46e5';

    /**
     * @return Options
     */
    public function options(): array
    {
        $options = ['accent_color' => self::DEFAULT_ACCENT, 'show_logo' => true, 'footer_text' => ['fr' => '', 'en' => '', 'pt' => '']];

        try {
            $row = EmailTemplate::query()->where('key', EmailTemplate::LAYOUT_KEY)->where('locale', EmailTemplate::LAYOUT_LOCALE)->first();
            $stored = $row === null ? null : json_decode($row->body, true);
        } catch (Throwable) {
            $stored = null;
        }

        if (is_array($stored)) {
            if (isset($stored['accent_color']) && is_string($stored['accent_color']) && preg_match('/^#[0-9a-f]{6}$/i', $stored['accent_color']) === 1) {
                $options['accent_color'] = strtolower($stored['accent_color']);
            }
            if (isset($stored['show_logo'])) {
                $options['show_logo'] = (bool) $stored['show_logo'];
            }
            foreach (TemplateCatalogue::LOCALES as $locale) {
                if (is_string($stored['footer_text'][$locale] ?? null)) {
                    $options['footer_text'][$locale] = $stored['footer_text'][$locale];
                }
            }
        }

        return $options;
    }

    /**
     * @param  Options  $options
     */
    public function save(array $options, ?int $userId): void
    {
        EmailTemplate::query()->updateOrCreate(
            ['key' => EmailTemplate::LAYOUT_KEY, 'locale' => EmailTemplate::LAYOUT_LOCALE],
            ['subject' => '', 'preheader' => null, 'body' => (string) json_encode($options), 'updated_by' => $userId],
        );
    }

    /**
     * @return array{name: string, url: string, support_email: string, logo_url: string, information: string}
     */
    public function site(): array
    {
        $logo = '';
        $information = '';

        try {
            $settings = new AppSettings;
            $logo = (string) ((new AppSettingsResource($settings))->site_logo ?? '');
            $information = trim((string) $settings->site_information);
        } catch (Throwable) {
        }

        $front = rtrim((string) config('app.url_frontend', config('app.url')), '/');

        return [
            'name' => (string) config('app.name'),
            'url' => $front,
            'support_email' => (string) config('mail.from.address'),
            'logo_url' => $logo !== '' ? $logo : $front.'/assets/img/logo/logo.png',
            'information' => $information,
        ];
    }

    public function html(string $subject, string $preheader, string $bodyHtml, string $locale): string
    {
        $options = $this->options();
        $site = $this->site();

        return view('emails.layout', [
            'locale' => $locale,
            'subject' => $subject,
            'preheader' => $preheader,
            'body' => $bodyHtml,
            'accent' => $options['accent_color'],
            'showLogo' => $options['show_logo'],
            'logoUrl' => $site['logo_url'],
            'siteName' => $site['name'],
            'siteUrl' => $site['url'],
            'supportEmail' => $site['support_email'],
            'footerLines' => $this->footerLines($options, $site, $locale),
        ])->render();
    }

    public function text(string $bodyText, string $locale): string
    {
        $options = $this->options();
        $site = $this->site();
        $footer = array_merge([$site['name']], $this->footerLines($options, $site, $locale), [$site['support_email']]);

        return $bodyText."\n\n-- \n".implode("\n", array_filter($footer, static fn (string $line): bool => $line !== ''));
    }

    /**
     * @param  Options  $options
     * @param  array{name: string, url: string, support_email: string, logo_url: string, information: string}  $site
     * @return list<string>
     */
    private function footerLines(array $options, array $site, string $locale): array
    {
        return array_values(array_filter([
            trim($options['footer_text'][$locale] ?? ''),
            $site['information'],
        ], static fn (string $line): bool => $line !== ''));
    }
}
