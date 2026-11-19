<?php

declare(strict_types=1);

namespace App\Http\Controllers\Studio;

use App\Http\Controllers\Controller;
use App\Http\Requests\Studio\SmsTestRequest;
use App\Models\SmsMessage;
use App\Services\Sms\AndroidGatewayApi;
use App\Services\Sms\SmsDispatcher;
use App\Services\Sms\SmsHealth;
use App\Services\Sms\SmsProviders;
use App\Services\Studio\PlatformSettings;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Throwable;

/**
 * Studio > SMS.
 *
 * - GET  /api/studio/sms                    status of each provider, counts of 24 h, options
 * - GET  /api/studio/sms/messages           the log (filters: status, purpose, from, to; page)
 * - POST /api/studio/sms/test               sends a test message to the number typed (reauth, throttled)
 * - POST /api/studio/sms/webhook/register   registers the delivery reports on the gateway (reauth)
 *
 * No response carries a full number, a credential or the signing key (the key
 * is only returned once, by the registration, when the gateway could not be
 * given it and it has to be typed in the application).
 */
class SmsController extends Controller
{
    public const PER_PAGE = 25;

    public function index(Request $request, SmsHealth $health, SmsProviders $providers): JsonResponse
    {
        $report = $health->report($request->boolean('fresh'));

        return new JsonResponse(['data' => $report + ['meta' => [
            'order' => $providers->order(),
            'purposes' => SmsMessage::PURPOSES,
            'statuses' => SmsMessage::STATUSES,
            'webhook_url' => $this->webhookUrl(),
            'webhook_configured' => (string) config('studio.sms.webhook_signing_key', '') !== '',
            'retention_days' => (int) config('studio.sms.retention_days', 30),
            'global_hourly_cap' => (int) config('studio.sms.global_hourly_cap', 0),
            'sms_enabled' => (bool) config('supabase-auth.sms.enabled', false),
        ]]]);
    }

    public function messages(Request $request): JsonResponse
    {
        $query = SmsMessage::query()->orderByDesc('created_at')->orderByDesc('id');

        if (in_array($request->query('status'), SmsMessage::STATUSES, true)) {
            $query->where('status', (string) $request->query('status'));
        }
        if (in_array($request->query('purpose'), SmsMessage::PURPOSES, true)) {
            $query->where('purpose', (string) $request->query('purpose'));
        }
        foreach (['from' => '>=', 'to' => '<='] as $name => $operator) {
            $date = $request->query($name);
            if (is_string($date) && strtotime($date) !== false) {
                $query->where('created_at', $operator, Carbon::parse($date)->utc());
            }
        }

        $page = $query->paginate(self::PER_PAGE);

        return new JsonResponse(['data' => [
            'items' => $page->getCollection()->map(fn (SmsMessage $m): array => [
                'id' => $m->id,
                'provider' => $m->provider,
                'recipient' => $m->recipient_masked,
                'purpose' => $m->purpose,
                'status' => $m->status,
                'body' => $m->body,
                'error' => $m->error,
                'attempts' => $m->attempts,
                'created_at' => $m->created_at?->toIso8601String(),
                'sent_at' => $m->sent_at?->toIso8601String(),
                'delivered_at' => $m->delivered_at?->toIso8601String(),
                'failed_at' => $m->failed_at?->toIso8601String(),
            ])->all(),
            'meta' => ['page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'total' => $page->total(), 'per_page' => self::PER_PAGE],
        ]]);
    }

    public function test(SmsTestRequest $request, SmsDispatcher $dispatcher, SmsHealth $health): JsonResponse
    {
        $phone = (string) $request->validated('phone');
        $text = (string) config('app.name', 'App').': SMS test '.now()->format('H:i');

        try {
            $message = $dispatcher->send($phone, $text, SmsMessage::TEST);
            $result = ['ok' => true, 'status' => $message->status, 'provider' => $message->provider, 'error' => null];
        } catch (Throwable $e) {
            $result = ['ok' => false, 'status' => SmsMessage::FAILED, 'provider' => null, 'error' => $dispatcher->scrub($e->getMessage())];
        }

        $health->forget();

        activity('studio')
            ->causedBy($request->user())
            ->event('sms.test_sent')
            ->withProperties(['recipient' => SmsMessage::mask($phone), 'ok' => $result['ok'], 'ip' => $request->ip()])
            ->log('studio sms');

        return new JsonResponse(['data' => $result]);
    }

    /**
     * The public address of the gateway reports: APP_URL, not the host the
     * administrator happens to be served from.
     */
    private function webhookUrl(): string
    {
        return rtrim((string) config('app.url'), '/').route('sms.webhooks.android-gateway', [], false);
    }

    public function registerWebhook(Request $request, AndroidGatewayApi $gateway, PlatformSettings $settings, SmsHealth $health): JsonResponse
    {
        if (! $gateway->configured()) {
            return new JsonResponse(['message' => 'The Android SMS gateway is not configured.', 'code' => 'gateway_not_configured'], 422);
        }

        $url = $this->webhookUrl();

        // The gateway only calls HTTPS addresses (or 127.0.0.1).
        if (! str_starts_with($url, 'https://') && ! str_starts_with($url, 'http://127.0.0.1')) {
            return new JsonResponse(['message' => 'The application must be reached over HTTPS (APP_URL) for the gateway to call it.', 'code' => 'https_required'], 422);
        }

        $key = (string) config('studio.sms.webhook_signing_key', '');
        $generated = $key === '' || $request->boolean('rotate');

        if ($generated) {
            $key = Str::random(48);
            $userId = $request->user()?->getAuthIdentifier();
            $settings->update([PlatformSettings::SMS_SIGNING_KEY => $key], [], [], is_numeric($userId) ? (int) $userId : null);
        }

        try {
            $pushed = $gateway->pushSigningKey($key);
            $events = $gateway->registerWebhooks($url);
        } catch (Throwable) {
            $health->forget();

            return new JsonResponse(['message' => 'The gateway could not register the webhooks.', 'code' => 'gateway_error'], 502);
        }

        $health->forget();

        activity('studio')
            ->causedBy($request->user())
            ->event('sms.webhook_registered')
            ->withProperties(['events' => $events, 'key_generated' => $generated, 'key_pushed' => $pushed, 'ip' => $request->ip()])
            ->log('studio sms');

        return (new JsonResponse(['data' => [
            'events' => $events,
            'url' => $url,
            'key_generated' => $generated,
            'key_pushed' => $pushed,
            // Only when the phone has to be given the key by hand: shown once.
            'signing_key' => $generated && ! $pushed ? $key : null,
        ]]))->header('Cache-Control', 'no-store');
    }
}
