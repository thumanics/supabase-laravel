<?php

declare(strict_types=1);

namespace Tests\Feature\Studio;

use App\Mail\AlertMail;
use App\Mail\RenderedTemplateMail;
use App\Models\EmailTemplate;
use App\Models\User;
use App\Notifications\ResetPasswordNotification;
use App\Notifications\sendEmailNotification;
use App\Services\Mail\HtmlSanitizer;
use App\Services\Mail\MailTemplates;
use App\Services\Mail\TemplateCatalogue;
use App\Services\Mail\TemplateException;
use App\Services\Mail\TemplateLanguage;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Spatie\Activitylog\Models\Activity;
use SupabaseLaravel\Auth\Notifications\InvitationNotification;
use SupabaseLaravel\Auth\Notifications\MagicLinkNotification;
use Tests\Feature\Auth\AuthTestCase;

/**
 * Studio > Modèles d'e-mails: the template language and its sanitizer, the
 * wiring of every e-mail (override, default, locale, fallback) and the screen's
 * endpoints (gates, validation, preview, test send).
 */
class EmailTemplatesTest extends AuthTestCase
{
    private const URL = '/api/studio/email-templates';

    /** @var array<string, mixed> */
    private array $device = ['jar' => []];

    protected function setUp(): void
    {
        parent::setUp();

        config(['app.name' => 'Acme', 'app.locale' => 'fr', 'app.url_frontend' => 'https://app.example.com/']);
    }

    private function override(string $key, string $locale, string $subject, string $body, string $preheader = ''): EmailTemplate
    {
        return EmailTemplate::query()->create(['key' => $key, 'locale' => $locale, 'subject' => $subject, 'preheader' => $preheader, 'body' => $body]);
    }

    private function templates(): MailTemplates
    {
        return app(MailTemplates::class);
    }

    private function actAs(string $role): User
    {
        $user = $this->makeUser($role);
        $this->device = $this->browserLogin($user);

        return $user;
    }

    // ---- template language ------------------------------------------------

    public function test_every_default_renders_in_every_language(): void
    {
        $catalogue = app(TemplateCatalogue::class);
        $this->assertCount(11, $catalogue->keys());

        foreach ($catalogue->keys() as $key) {
            foreach (TemplateCatalogue::LOCALES as $locale) {
                $mail = $this->templates()->renderDraft($key, $locale, ...array_values($catalogue->default($key, $locale)));
                $this->assertNotSame('', $mail->subject, "$key/$locale");
                $this->assertStringContainsString('<html lang="'.$locale.'"', $mail->html);
                $this->assertStringNotContainsString('{{', $mail->html, "$key/$locale");
                $this->assertStringNotContainsString('{%', $mail->text, "$key/$locale");
                $this->assertNotSame('', trim($mail->text));
            }
        }
    }

    public function test_a_variable_is_escaped_and_cannot_add_markdown_or_links(): void
    {
        $user = User::factory()->create(['first_name' => '<script>alert(1)</script>', 'last_name' => '[x](https://evil.test)']);
        $this->override('account.blocked', 'fr', 'Hello {{ user.name }}', "Bonjour **{{ user.name }}**\n\n{% button action_url \"Go\" %}");

        $mail = $this->templates()->render('account.blocked', 'fr', ['action_url' => 'https://app.example.com/x'], $user);

        $this->assertStringNotContainsString('<script>', $mail->html);
        $this->assertStringContainsString('&lt;script&gt;alert(1)&lt;/script&gt;', $mail->html);
        $this->assertStringNotContainsString('href="https://evil.test"', $mail->html);
        $this->assertStringContainsString('href="https://app.example.com/x"', $mail->html);
        $this->assertTrue($mail->custom);
        $this->assertStringContainsString('<script>', $mail->subject, 'the subject is plain text, the mail client never renders it as HTML');
    }

    public function test_the_sanitizer_keeps_the_allowlist_only(): void
    {
        $dirty = '<p onclick="x()">Hi <a href="javascript:alert(1)">bad</a> <a href=" JaVa&#x09;script:alert(1)">bad2</a> '
            .'<a href="https://ok.test/a" onmouseover="x()" style="color:red">ok</a> <a href="mailto:a@b.test">m</a> '
            .'<a href="//evil.test">proto</a></p><script>alert(1)</script><style>p{}</style><iframe src="x"></iframe>'
            .'<img src="x" onerror="x()"><svg onload="x()"></svg><form action="x"><input></form><div class="x">div<b>bold</b></div>';

        $clean = (new HtmlSanitizer)->clean($dirty);

        foreach (['<script', 'alert(1)</', 'onclick', 'onmouseover', 'onerror', 'onload', 'javascript', 'style', '<iframe', '<img', '<svg', '<form', '<div', 'class=', '//evil.test'] as $needle) {
            $this->assertStringNotContainsStringIgnoringCase($needle, $clean, $needle);
        }
        $this->assertStringContainsString('href="https://ok.test/a"', $clean);
        $this->assertStringContainsString('href="mailto:a@b.test"', $clean);
        $this->assertStringContainsString('<b>bold</b>', $clean);
        $this->assertStringContainsString('bad', $clean);
    }

    public function test_raw_markdown_html_and_unsafe_links_are_neutralised(): void
    {
        $this->override('account.notification', 'fr', 'S', "<script>alert(1)</script>\n\n[click](javascript:alert(1)) <img src=x onerror=alert(1)>\n\n**ok** [fine](https://fine.test)");

        $html = $this->templates()->render('account.notification', 'fr')->html;

        $this->assertStringNotContainsString('<script', $html);
        $this->assertStringNotContainsString('javascript:', $html);
        $this->assertStringNotContainsString('onerror', $html);
        $this->assertStringContainsString('<strong>ok</strong>', $html);
        $this->assertStringContainsString('href="https://fine.test"', $html);
    }

    public function test_conditions_buttons_codes_and_the_text_part(): void
    {
        $this->override('account.created', 'fr', 'S', "{% if temporary_password %}Code :{% else %}Rien{% endif %}\n\n{% code temporary_password %}\n\n{% button action_url \"Entrer chez {{ site.name }}\" %}\n\n- un\n- deux\n\n[doc]({{{ action_url }}})");

        $mail = $this->templates()->render('account.created', 'fr', ['action_url' => 'https://app.example.com/login', 'temporary_password' => 'Tmp-1234']);

        $this->assertStringContainsString('Code :', $mail->html);
        $this->assertStringContainsString('Tmp-1234', $mail->html);
        $this->assertStringContainsString('Entrer chez Acme', $mail->html);
        $this->assertStringContainsString('<li>un</li>', $mail->html);
        $this->assertStringContainsString('Entrer chez Acme : https://app.example.com/login', $mail->text);
        $this->assertStringContainsString('- un', $mail->text);
        $this->assertStringContainsString('doc (https://app.example.com/login)', $mail->text);
        $this->assertStringNotContainsString('<', $mail->text);

        $empty = $this->templates()->render('account.created', 'fr', ['action_url' => 'https://app.example.com/login', 'temporary_password' => '']);
        $this->assertStringContainsString('Rien', $empty->html);
    }

    public function test_the_language_refuses_what_is_unknown_or_unsafe(): void
    {
        $language = new TemplateLanguage;
        $variables = app(TemplateCatalogue::class)->variables('auth.confirm_signup');

        $this->assertSame([], $language->check('Hi {{ user.name }} {{{ action_url }}}', $variables));
        $this->assertContains('Unknown variable "nope".', $language->check('{{ nope }}', $variables));
        $this->assertContains('Unknown variable "nope".', $language->check('{% if nope %}x{% endif %}', $variables));
        $this->assertNotSame([], $language->check('{{{ user.name }}}', $variables), 'raw output of a text variable');
        $this->assertNotSame([], $language->check('{% button user.name "x" %}', $variables));
        $this->assertNotSame([], $language->check('{% if user.name %}x', $variables));
        $this->assertNotSame([], $language->check('x {% endif %}', $variables));
        $this->assertNotSame([], $language->check('{{ user.name', $variables));
        $this->assertNotSame([], $language->check('{% eval system("ls") %}', $variables));
        $this->assertNotSame([], $language->check('{{{ action_url }}}', $variables, true));
        $this->assertSame([], $language->check('{% if user.name %}{{ user.name }}{% else %}x{% endif %} {% if action_url %}{% if site.name %}y{% endif %}{% endif %}', $variables));

        $this->expectException(TemplateException::class);
        $language->renderBody('[x]({{{ action_url }}})', $variables, ['action_url' => 'javascript:alert(1)'], '#4f46e5');
    }

    public function test_blade_and_php_in_a_template_stay_text(): void
    {
        $this->override('account.notification', 'fr', 'S', '@php echo 1; @endphp {{ 7*7 }} <?php echo 2; ?> @{{ x }}');

        $mail = $this->templates()->render('account.notification', 'fr');

        $this->assertFalse($mail->custom, 'an invalid override (unknown tag) falls back to the default');
    }

    // ---- wiring -----------------------------------------------------------

    public function test_account_mails_use_the_override_when_present_and_the_default_otherwise(): void
    {
        $user = User::factory()->create();

        $default = (new sendEmailNotification('account_blocked', $user, 'https://app.example.com', 'fr'))->toMail($user);
        $this->assertSame('Acme - Votre compte a été bloqué', $default->subject);

        $this->override('account.blocked', 'fr', 'Bloqué chez {{ site.name }}', "Salut\n\n{% button action_url \"Aide\" %}");
        $custom = (new sendEmailNotification('account_blocked', $user, 'https://app.example.com', 'fr'))->toMail($user);
        $this->assertSame('Bloqué chez Acme', $custom->subject);
        $this->assertStringContainsString('Aide', $custom->viewData['html']);
        $this->assertNotSame('', $custom->viewData['text']);

        $otherLocale = (new sendEmailNotification('account_blocked', $user, 'https://app.example.com', 'en'))->toMail($user);
        $this->assertSame('Acme - Account blocked', $otherLocale->subject, 'an override of fr does not touch en');
    }

    public function test_every_type_of_the_account_notification_has_a_template(): void
    {
        $user = User::factory()->create();
        $expected = [
            'verify_email' => 'Acme - Vérification de votre adresse email',
            'reset_password' => 'Acme - Réinitialisation de votre mot de passe',
            'notification_rappel' => 'Acme - Rappel de sécurité',
            'account_unblocked' => 'Acme - Votre compte a été débloqué',
            'unaccount_blocked' => 'Acme - Votre compte a été débloqué',
            'account_created' => 'Votre compte Acme a été créé',
            'otpz' => 'Se connecter à Acme',
            'anything' => 'Acme - Notification importante',
        ];

        foreach ($expected as $type => $subject) {
            $code = in_array($type, ['otpz', 'account_created'], true) ? '12-34-56' : null;
            $mail = (new sendEmailNotification($type, $user, 'https://app.example.com/x', 'fr', $code))->toMail($user);
            $this->assertSame($subject, $mail->subject, $type);
        }

        $otp = (new sendEmailNotification('otpz', $user, 'https://app.example.com/', 'fr', '12-34-56'))->toMail($user);
        $this->assertStringContainsString('123456', $otp->viewData['html']);
        $created = (new sendEmailNotification('account_created', $user, 'https://app.example.com/login', 'fr', 'Tmp-Pass-9'))->toMail($user);
        $this->assertStringContainsString('Tmp-Pass-9', $created->viewData['html']);
    }

    public function test_the_locale_is_the_given_one_then_the_user_then_the_app_then_fr(): void
    {
        $user = User::factory()->create();
        $templates = $this->templates();

        $this->assertSame('pt', $templates->locale('pt', $user));
        $this->assertSame('en', $templates->locale('en-GB', $user));
        $this->assertSame('fr', $templates->locale('de', $user), 'unknown: the user (app locale fr)');

        config(['app.locale' => 'en']);
        $this->assertSame('en', $templates->locale(null, $user));
        $this->assertSame('en', $templates->locale('xx'));

        app()->setLocale('xx');
        config(['app.locale' => 'xx']);
        $this->assertSame('fr', $templates->locale(null, $user));
    }

    public function test_the_legacy_laravel_notifications_use_the_templates(): void
    {
        $user = User::factory()->create(['email_verified_at' => null]);
        $this->override('auth.reset_password', 'fr', 'Reset {{ site.name }}', "Salut\n\n{% button action_url \"Reset\" %}");

        ResetPasswordNotification::createUrlUsing(fn (): string => 'https://app.example.com/reset-password?token=tok');
        $reset = (new ResetPasswordNotification('tok'))->toMail($user);
        ResetPasswordNotification::createUrlUsing(null);
        $this->assertSame('Reset Acme', $reset->subject);
        $this->assertStringContainsString('reset-password', $reset->viewData['html']);
    }

    public function test_the_package_mails_use_the_templates_with_an_override(): void
    {
        $user = User::factory()->create();

        $magic = (new MagicLinkNotification('https://app.example.com/cb?token=t', 15))->toMail($user);
        $this->assertSame('Votre lien de connexion à Acme', $magic->subject);
        $this->assertStringContainsString('15 minutes', $magic->viewData['html']);

        $this->override('auth.magic_link', 'fr', 'Lien {{ site.name }}', "Cliquez\n\n{% button action_url \"Go\" %}");
        $this->assertSame('Lien Acme', (new MagicLinkNotification('https://app.example.com/cb?token=t', 15))->toMail($user)->subject);

        $invite = (new InvitationNotification('https://app.example.com/cb?token=i', 120))->toMail($user);
        $this->assertSame('Vous êtes invité sur Acme', $invite->subject);
        $this->assertStringContainsString('2 heure(s)', $invite->viewData['html']);
        $this->override('auth.invite', 'fr', 'Invité {{ site.name }}', 'Bienvenue');
        $this->assertSame('Invité Acme', (new InvitationNotification('https://app.example.com/cb?token=i', 120))->toMail($user)->subject);
    }

    public function test_the_alert_mail_uses_the_template(): void
    {
        $message = ['kind' => 'fired', 'severity' => 'critical', 'title' => 'CPU <b>high</b>', 'text' => 'Too much', 'rule' => 'CPU', 'metric' => 'cpu', 'value' => 91.5, 'unit' => '%', 'at' => '2026-11-20 10:00'];

        $mail = new AlertMail($message);
        $this->assertSame('[CRITICAL] CPU <b>high</b>', $mail->envelope()->subject);
        $this->assertStringContainsString('CPU &lt;b&gt;high&lt;/b&gt;', $mail->content()->with['html']);

        $this->override('ops.alert', 'fr', 'ALERTE {{ alert.rule }}', 'Valeur {{ alert.value }}{{ alert.unit }}');
        $custom = new AlertMail($message);
        $this->assertSame('ALERTE CPU', $custom->envelope()->subject);
        $this->assertStringContainsString('Valeur 91.5%', $custom->content()->with['html']);
    }

    public function test_an_override_that_fails_falls_back_to_the_default_and_logs_a_warning(): void
    {
        Log::spy();
        $user = User::factory()->create();
        $this->override('account.blocked', 'fr', 'Sujet {{ user.name }}', 'Texte {{{ user.name }}} {{ unknown.thing }}');

        $mail = (new sendEmailNotification('account_blocked', $user, 'https://app.example.com', 'fr'))->toMail($user);

        $this->assertSame('Acme - Votre compte a été bloqué', $mail->subject);
        Log::shouldHaveReceived('warning')->once()->withArgs(fn (string $message, array $context): bool => $context['key'] === 'account.blocked' && $context['locale'] === 'fr');

        $this->override('account.unblocked', 'fr', 'Ok', 'Corps {{ action_url }}');
        $this->assertTrue($this->templates()->render('account.unblocked', 'fr', ['action_url' => 'https://a.test'])->custom);

        EmailTemplate::query()->where('key', 'account.unblocked')->update(['subject' => '']);
        $this->assertFalse($this->templates()->render('account.unblocked', 'fr', ['action_url' => 'https://a.test'])->custom, 'an empty subject is a broken template');
    }

    public function test_the_layout_carries_the_logo_accent_footer_and_the_dark_mode(): void
    {
        $this->actAs('admin');
        $this->send($this->device, 'PUT', self::URL.'/layout', ['accent_color' => '#e11d48', 'show_logo' => true, 'footer_text' => ['fr' => 'Pied <i>perso</i>', 'en' => '', 'pt' => '']])->assertOk();

        $html = $this->templates()->render('account.notification', 'fr', ['action_url' => 'https://app.example.com'])->html;

        $this->assertStringContainsString('https://app.example.com/assets/img/logo/logo.png', $html);
        $this->assertStringContainsString('#e11d48', $html);
        $this->assertStringContainsString('Pied &lt;i&gt;perso&lt;/i&gt;', $html);
        $this->assertStringContainsString('prefers-color-scheme: dark', $html);
        $this->assertStringContainsString('width=device-width', $html);

        $this->send($this->device, 'PUT', self::URL.'/layout', ['accent_color' => '#e11d48', 'show_logo' => false])->assertOk();
        $this->assertStringNotContainsString('<img', $this->templates()->render('account.notification', 'fr', ['action_url' => 'https://app.example.com'])->html);

        $this->send($this->device, 'PUT', self::URL.'/layout', ['accent_color' => 'red', 'show_logo' => true])->assertStatus(422)->assertJsonValidationErrors('accent_color');
    }

    // ---- endpoints --------------------------------------------------------

    public function test_only_an_administrator_reaches_the_endpoints(): void
    {
        $this->actAs('user');
        $this->send($this->device, 'GET', self::URL)->assertForbidden();
        $this->send($this->device, 'PUT', self::URL.'/account.blocked/fr', ['subject' => 's', 'body' => 'b'])->assertForbidden();
        $this->send($this->device, 'POST', self::URL.'/account.blocked/fr/test', ['subject' => 's', 'body' => 'b', 'to' => 'a@b.test'])->assertForbidden();

        $guest = ['jar' => []];
        $this->send($guest, 'GET', self::URL)->assertUnauthorized();
        $this->assertSame(0, EmailTemplate::query()->count());
    }

    public function test_the_list_groups_the_templates_and_tells_default_from_custom(): void
    {
        $this->actAs('admin');
        $this->override('auth.magic_link', 'pt', 'S', 'B');
        $this->override(EmailTemplate::LAYOUT_KEY, EmailTemplate::LAYOUT_LOCALE, '', '{}');

        $data = $this->send($this->device, 'GET', self::URL)->assertOk()->json('data');

        $this->assertSame(['auth', 'account', 'ops'], array_column($data['groups'], 'key'));
        $auth = collect($data['groups'][0]['templates'])->keyBy('key');
        $this->assertTrue($auth['auth.magic_link']['locales']['pt']['custom']);
        $this->assertFalse($auth['auth.magic_link']['locales']['fr']['custom']);
        $this->assertSame(11, collect($data['groups'])->sum(fn (array $g): int => count($g['templates'])));
        $this->assertSame('#4f46e5', $data['layout']['accent_color']);
    }

    public function test_show_update_and_reset(): void
    {
        $admin = $this->actAs('admin');
        $url = self::URL.'/auth.magic_link/en';

        $show = $this->send($this->device, 'GET', $url)->assertOk()->assertJsonPath('data.custom', false);
        $this->assertSame($show->json('data.default.subject'), $show->json('data.subject'));
        $this->assertContains('action_url', array_column($show->json('data.variables'), 'name'));

        $this->send($this->device, 'PUT', $url, ['subject' => 'Hi {{ user.name }}', 'preheader' => 'pre', 'body' => "Hello\n\n{% button action_url \"Go\" %}"])
            ->assertOk()->assertJsonPath('data.custom', true)->assertJsonPath('data.subject', 'Hi {{ user.name }}');
        $this->assertSame($admin->id, EmailTemplate::query()->where('key', 'auth.magic_link')->value('updated_by'));

        $activity = Activity::query()->where('event', 'email_template.updated')->latest('id')->first();
        $this->assertSame('auth.magic_link', $activity->properties['key']);
        $this->assertSame('en', $activity->properties['locale']);
        $this->assertStringNotContainsString('Hello', (string) json_encode($activity->properties));

        $this->send($this->device, 'DELETE', $url)->assertOk()->assertJsonPath('data.custom', false);
        $this->assertSame(0, EmailTemplate::query()->count());
        $this->assertNotNull(Activity::query()->where('event', 'email_template.reset')->first());

        $this->send($this->device, 'GET', self::URL.'/nope.nope/fr')->assertNotFound();
        $this->send($this->device, 'GET', self::URL.'/auth.magic_link/de')->assertNotFound();
    }

    public function test_an_unknown_variable_or_a_bad_tag_is_refused_at_save_time(): void
    {
        $this->actAs('admin');
        $url = self::URL.'/auth.magic_link/fr';

        $this->send($this->device, 'PUT', $url, ['subject' => 'S', 'body' => 'Hello {{ user.password }}'])
            ->assertStatus(422)->assertJsonValidationErrors('body')->assertJsonPath('errors.body.0', 'Unknown variable "user.password".');
        $this->send($this->device, 'PUT', $url, ['subject' => 'S {{ nope }}', 'body' => 'b'])->assertStatus(422)->assertJsonValidationErrors('subject');
        $this->send($this->device, 'PUT', $url, ['subject' => 'S', 'preheader' => '{{ nope }}', 'body' => 'b'])->assertStatus(422)->assertJsonValidationErrors('preheader');
        $this->send($this->device, 'PUT', $url, ['subject' => 'S', 'body' => '{{{ user.name }}}'])->assertStatus(422)->assertJsonValidationErrors('body');
        $this->send($this->device, 'PUT', $url, ['subject' => 'S', 'body' => '{% if user.name %}never closed'])->assertStatus(422)->assertJsonValidationErrors('body');
        $this->send($this->device, 'PUT', $url, ['subject' => '', 'body' => ''])->assertStatus(422)->assertJsonValidationErrors(['subject', 'body']);
        $this->send($this->device, 'PUT', $url, ['subject' => 'S', 'body' => str_repeat('a', 20001)])->assertStatus(422);

        $this->assertSame(0, EmailTemplate::query()->count());
    }

    public function test_writes_need_a_recent_authentication(): void
    {
        $this->actAs('admin');
        $this->travel(10)->minutes();

        $this->send($this->device, 'GET', self::URL)->assertOk();
        $this->send($this->device, 'PUT', self::URL.'/auth.magic_link/fr', ['subject' => 'S', 'body' => 'b'])->assertStatus(403)->assertJsonPath('reauthentication_required', true);
        $this->send($this->device, 'DELETE', self::URL.'/auth.magic_link/fr')->assertStatus(403);
        $this->send($this->device, 'PUT', self::URL.'/layout', ['accent_color' => '#000000', 'show_logo' => true])->assertStatus(403);
        $this->send($this->device, 'POST', self::URL.'/auth.magic_link/fr/test', ['subject' => 'S', 'body' => 'b', 'to' => 'a@b.test'])->assertStatus(403);
        $this->send($this->device, 'POST', self::URL.'/auth.magic_link/fr/preview', ['subject' => 'S', 'body' => 'b'])->assertOk();
    }

    public function test_the_preview_renders_the_draft_with_sample_data(): void
    {
        $this->actAs('admin');

        $response = $this->send($this->device, 'POST', self::URL.'/auth.magic_link/fr/preview', [
            'subject' => 'Salut {{ user.name }}',
            'preheader' => 'Pré {{ site.name }}',
            'body' => "Bonjour **{{ user.name }}**\n\n{% button action_url \"Go\" %}\n\n<script>x()</script>",
        ])->assertOk();

        $this->assertSame('Salut Awa Diallo', $response->json('data.subject'));
        $this->assertStringContainsString('<strong>Awa Diallo</strong>', $response->json('data.html'));
        $this->assertStringContainsString('Pré Acme', $response->json('data.html'));
        $this->assertStringNotContainsString('<script', $response->json('data.html'));
        $this->assertStringContainsString('Go : https://app.example.com/auth/callback', $response->json('data.text'));

        $this->send($this->device, 'POST', self::URL.'/auth.magic_link/fr/preview', ['subject' => 'S', 'body' => '{{ nope }}'])->assertStatus(422);
        $this->assertSame(0, EmailTemplate::query()->count(), 'a preview stores nothing');
    }

    public function test_the_test_send_goes_to_the_typed_address_only(): void
    {
        Mail::fake();
        $this->actAs('admin');
        $url = self::URL.'/auth.magic_link/fr/test';

        $this->send($this->device, 'POST', $url, ['subject' => 'Essai {{ site.name }}', 'body' => "Hello\n\n{% button action_url \"Go\" %}", 'to' => 'dest@example.com'])
            ->assertOk()->assertJsonPath('data.ok', true);

        Mail::assertSent(RenderedTemplateMail::class, fn (RenderedTemplateMail $mail): bool => $mail->hasTo('dest@example.com')
            && $mail->envelope()->subject === '[TEST] Essai Acme' && str_contains($mail->content()->with['html'], 'Go'));
        $this->assertNotNull(Activity::query()->where('event', 'email_template.test_sent')->first());

        $this->send($this->device, 'POST', $url, ['subject' => 'S', 'body' => 'b', 'to' => 'not-an-address'])->assertStatus(422)->assertJsonValidationErrors('to');
        $this->send($this->device, 'POST', $url, ['subject' => 'S', 'body' => '{{ nope }}', 'to' => 'dest@example.com'])->assertStatus(422);
        Mail::assertSentCount(1);
    }

    public function test_the_test_send_is_throttled(): void
    {
        Mail::fake();
        $this->actAs('admin');

        $codes = [];
        for ($i = 0; $i < 7; $i++) {
            $codes[] = $this->send($this->device, 'POST', self::URL.'/auth.magic_link/fr/test', ['subject' => 'S', 'body' => 'b', 'to' => 'dest@example.com'])->status();
        }

        $this->assertSame(200, $codes[0]);
        $this->assertSame(429, end($codes));
    }
}
