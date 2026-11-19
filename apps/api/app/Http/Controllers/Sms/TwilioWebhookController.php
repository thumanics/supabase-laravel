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
 * POST /api/sms/webhooks/twilio: the status callback of Twilio (set it with
 * TWILIO_STATUS_CALLBACK, the public URL of this route). Twilio signs the
 * request: `X-Twilio-Signature` is the base64 HMAC-SHA1, with the auth token,
 * of the URL followed by every POST parameter (name then value, sorted by
 * name). Without an auth token the route is a 404; a wrong signature a 401.
 * `MessageSid` finds the message, `MessageStatus` moves it.
 */
class TwilioWebhookController extends Controller
{
    public function __invoke(Request $request, SmsDeliveryReports $reports): JsonResponse
    {
        $token = (string) config('supabase-auth.sms.twilio.auth_token', '');

        if ($token === '') {
            abort(404);
        }

        $url = (string) (config('supabase-auth.sms.twilio.status_callback') ?: $request->url());
        $params = $request->post();
        ksort($params);
        $data = $url;
        foreach ($params as $name => $value) {
            $data .= $name.(is_scalar($value) ? (string) $value : '');
        }

        $expected = base64_encode(hash_hmac('sha1', $data, $token, true));

        if (! hash_equals($expected, (string) $request->header('X-Twilio-Signature', ''))) {
            return new JsonResponse(['message' => 'Unauthorized.'], 401);
        }

        $status = match ((string) $request->input('MessageStatus')) {
            'sent' => SmsMessage::SENT,
            'delivered' => SmsMessage::DELIVERED,
            'failed', 'undelivered' => SmsMessage::FAILED,
            default => null,
        };
        $sid = (string) $request->input('MessageSid');

        if ($status === null || $sid === '') {
            return new JsonResponse(['data' => ['ignored' => true]], 202);
        }

        $code = $request->input('ErrorCode');
        $known = $reports->apply(SmsProviders::TWILIO, $sid, $status, null, is_scalar($code) && $code !== '' ? 'Twilio error '.$code : null);

        return new JsonResponse(['data' => ['ok' => true]], $known ? 200 : 202);
    }
}
