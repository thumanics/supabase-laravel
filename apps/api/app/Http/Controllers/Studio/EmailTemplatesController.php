<?php

declare(strict_types=1);

namespace App\Http\Controllers\Studio;

use App\Http\Controllers\Controller;
use App\Http\Requests\Studio\EmailLayoutRequest;
use App\Http\Requests\Studio\EmailTemplateRequest;
use App\Http\Requests\Studio\EmailTemplateTestRequest;
use App\Mail\RenderedTemplateMail;
use App\Models\EmailTemplate;
use App\Services\Mail\MailTemplates;
use App\Services\Mail\TemplateCatalogue;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Mail;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Throwable;

/**
 * Studio > Modèles d'e-mails.
 *
 * - GET    /api/studio/email-templates                       the templates by group, the status of each language, the layout options
 * - GET    /api/studio/email-templates/{key}/{locale}        the template in force, its default and its variables
 * - PUT    /api/studio/email-templates/{key}/{locale}        stores an override (reauth, throttled)
 * - DELETE /api/studio/email-templates/{key}/{locale}        back to the default (reauth, throttled)
 * - POST   /api/studio/email-templates/{key}/{locale}/preview  renders a draft with sample data
 * - POST   /api/studio/email-templates/{key}/{locale}/test     sends a draft to an address (reauth, throttled)
 * - PUT    /api/studio/email-templates/layout                accent colour, logo, footer texts (reauth, throttled)
 *
 * The activity log keeps the key and the locale, never the body.
 */
class EmailTemplatesController extends Controller
{
    public function __construct(private readonly MailTemplates $templates, private readonly TemplateCatalogue $catalogue) {}

    public function index(): JsonResponse
    {
        $overrides = EmailTemplate::query()
            ->where('key', '!=', EmailTemplate::LAYOUT_KEY)
            ->get()
            ->groupBy('key');

        $groups = [];
        foreach (TemplateCatalogue::GROUPS as $group) {
            $items = [];
            foreach ($this->catalogue->keys() as $key) {
                if ($this->catalogue->group($key) !== $group) {
                    continue;
                }
                $locales = [];
                foreach (TemplateCatalogue::LOCALES as $locale) {
                    $row = ($overrides[$key] ?? collect())->firstWhere('locale', $locale);
                    $locales[$locale] = ['custom' => $row !== null, 'updated_at' => $row?->updated_at?->toIso8601String()];
                }
                $items[] = ['key' => $key, 'locales' => $locales];
            }
            $groups[] = ['key' => $group, 'templates' => $items];
        }

        return new JsonResponse(['data' => [
            'groups' => $groups,
            'locales' => TemplateCatalogue::LOCALES,
            'layout' => $this->templates->layout()->options(),
        ]]);
    }

    public function show(string $key, string $locale): JsonResponse
    {
        $this->assertKnown($key, $locale);

        $row = EmailTemplate::query()->where('key', $key)->where('locale', $locale)->first();
        $default = $this->catalogue->default($key, $locale);

        return new JsonResponse(['data' => [
            'key' => $key,
            'locale' => $locale,
            'custom' => $row !== null,
            'subject' => $row !== null ? $row->subject : $default['subject'],
            'preheader' => $row !== null ? (string) $row->preheader : $default['preheader'],
            'body' => $row !== null ? $row->body : $default['body'],
            'default' => $default,
            'updated_at' => $row?->updated_at?->toIso8601String(),
            'variables' => $this->variables($key),
        ]]);
    }

    public function update(EmailTemplateRequest $request, string $key, string $locale): JsonResponse
    {
        $this->assertKnown($key, $locale);

        EmailTemplate::query()->updateOrCreate(
            ['key' => $key, 'locale' => $locale],
            [
                'subject' => (string) $request->validated('subject'),
                'preheader' => (string) ($request->validated('preheader') ?? ''),
                'body' => (string) $request->validated('body'),
                'updated_by' => $request->user()?->getAuthIdentifier(),
            ],
        );

        $this->log($request, 'email_template.updated', $key, $locale);

        return $this->show($key, $locale);
    }

    public function destroy(Request $request, string $key, string $locale): JsonResponse
    {
        $this->assertKnown($key, $locale);

        EmailTemplate::query()->where('key', $key)->where('locale', $locale)->delete();

        $this->log($request, 'email_template.reset', $key, $locale);

        return $this->show($key, $locale);
    }

    public function preview(EmailTemplateRequest $request, string $key, string $locale): JsonResponse
    {
        $this->assertKnown($key, $locale);

        $mail = $this->templates->renderDraft($key, $locale, (string) $request->validated('subject'), (string) ($request->validated('preheader') ?? ''), (string) $request->validated('body'));

        return new JsonResponse(['data' => ['subject' => $mail->subject, 'html' => $mail->html, 'text' => $mail->text]]);
    }

    public function test(EmailTemplateTestRequest $request, string $key, string $locale): JsonResponse
    {
        $this->assertKnown($key, $locale);

        $mail = $this->templates->renderDraft($key, $locale, (string) $request->validated('subject'), (string) ($request->validated('preheader') ?? ''), (string) $request->validated('body'));
        $sent = true;
        $error = null;

        try {
            Mail::to((string) $request->validated('to'))->send(new RenderedTemplateMail('[TEST] '.$mail->subject, $mail->html, $mail->text));
        } catch (Throwable $e) {
            $sent = false;
            $error = 'The mail could not be sent.';
            report($e);
        }

        $this->log($request, 'email_template.test_sent', $key, $locale, ['ok' => $sent]);

        return new JsonResponse(['data' => ['ok' => $sent, 'error' => $error]]);
    }

    public function layout(EmailLayoutRequest $request): JsonResponse
    {
        $footer = (array) $request->validated('footer_text', []);

        $this->templates->layout()->save([
            'accent_color' => strtolower((string) $request->validated('accent_color')),
            'show_logo' => (bool) $request->validated('show_logo'),
            'footer_text' => [
                'fr' => trim((string) ($footer['fr'] ?? '')),
                'en' => trim((string) ($footer['en'] ?? '')),
                'pt' => trim((string) ($footer['pt'] ?? '')),
            ],
        ], $request->user()?->getAuthIdentifier());

        activity('studio')
            ->causedBy($request->user())
            ->event('email_template.layout_updated')
            ->withProperties(['ip' => $request->ip()])
            ->log('studio email templates');

        return new JsonResponse(['data' => ['layout' => $this->templates->layout()->options()]]);
    }

    /**
     * @return list<array{name: string, type: string, sample: string}>
     */
    private function variables(string $key): array
    {
        $out = [];
        foreach ($this->catalogue->variables($key) as $name => $variable) {
            $out[] = ['name' => $name, 'type' => $variable['type'], 'sample' => $variable['sample']];
        }

        return $out;
    }

    private function assertKnown(string $key, string $locale): void
    {
        if (! $this->catalogue->has($key) || ! in_array($locale, TemplateCatalogue::LOCALES, true)) {
            throw new NotFoundHttpException;
        }
    }

    /**
     * @param  array<string, mixed>  $extra
     */
    private function log(Request $request, string $event, string $key, string $locale, array $extra = []): void
    {
        activity('studio')
            ->causedBy($request->user())
            ->event($event)
            ->withProperties(['key' => $key, 'locale' => $locale, 'ip' => $request->ip()] + $extra)
            ->log('studio email templates');
    }
}
