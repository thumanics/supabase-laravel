<?php

declare(strict_types=1);

namespace App\Http\Controllers\Sms;

use App\Http\Controllers\Controller;
use App\Models\SmsMessage;
use App\Services\Sms\SmsDeliveryReports;
use App\Services\Sms\SmsProviders;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * POST /api/sms/webhooks/android-gateway: the delivery reports of the
 * "SMS Gateway for Android" (https://docs.sms-gate.app/features/webhooks/).
 *
 * The body is `{id, webhookId, deviceId, event, payload}`; the events used are
 * `sms:sent`, `sms:delivered` and `sms:failed`, whose payload carries
 * `messageId` (and `reason` for a failure). The request is signed: headers
 * `X-Signature` (hexadecimal HMAC-SHA256) and `X-Timestamp` (Unix seconds),
 * computed over the raw body followed by the timestamp, with the signing key
 * of the gateway.
 *
 * Without a signing key the route does not exist (404). A bad signature, or a
 * timestamp more than studio.sms.webhook_tolerance (5 minutes) away from now,
 * is a 401 that says nothing more. A report for a message the log does not
 * know is acknowledged (202) so that the gateway does not retry it for days.
 * Reports are idempotent (SmsDeliveryReports).
 */
class GatewayWebhookController extends Controller
{
    private const EVENTS = [
        'sms:sent' => SmsMessage::SENT,
        'sms:delivered' => SmsMessage::DELIVERED,
        'sms:failed' => SmsMessage::FAILED,
    ];

    public function __invoke(Request $request, SmsDeliveryReports $reports): JsonResponse
    {
        $key = (string) config('studio.sms.webhook_signing_key', '');

        if ($key === '') {
            abort(404);
        }

        $timestamp = (string) $request->header('X-Timestamp', '');
        $signature = strtolower((string) $request->header('X-Signature', ''));
        $tolerance = max(1, (int) config('studio.sms.webhook_tolerance', 300));

        if (preg_match('/^\d{9,12}$/', $timestamp) !== 1 || abs(now()->getTimestamp() - (int) $timestamp) > $tolerance) {
            return new JsonResponse(['message' => 'Unauthorized.'], 401);
        }

        $expected = hash_hmac('sha256', $request->getContent().$timestamp, $key);

        if (! hash_equals($expected, $signature)) {
            return new JsonResponse(['message' => 'Unauthorized.'], 401);
        }

        $event = $request->json('event');
        $payload = $request->json('payload');
        $status = is_string($event) ? (self::EVENTS[$event] ?? null) : null;
        $messageId = is_array($payload) ? ($payload['messageId'] ?? null) : null;

        if ($status === null || ! is_string($messageId) || $messageId === '') {
            return new JsonResponse(['data' => ['ignored' => true]], 202);
        }

        $at = $payload[match ($status) {
            SmsMessage::SENT => 'sentAt',
            SmsMessage::DELIVERED => 'deliveredAt',
            default => 'failedAt',
        }] ?? null;
        $reason = $payload['reason'] ?? null;

        $known = $reports->apply(
            SmsProviders::ANDROID_GATEWAY,
            $messageId,
            $status,
            is_string($at) ? $at : null,
            is_string($reason) ? $reason : null,
        );

        return new JsonResponse(['data' => ['ok' => true]], $known ? 200 : 202);
    }
}
