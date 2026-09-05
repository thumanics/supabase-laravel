<?php

namespace App\Notifications;

use App\Models\AssetAlert;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;

/**
 * "An asset just started drifting, or drifted further."
 *
 * Sent to the administrators by AssetAlertEvaluator when an alert is RAISED or
 * ESCALATED — never on a routine re-evaluation, otherwise the daily run would
 * mail the same shortfall every morning until somebody fixed it.
 *
 * The database payload follows the shape UserSpecificNotification writes and
 * UserNotificationsController serves (`message`, `notification_type`,
 * `model_type`), so the existing bell in the Angular app renders it without a
 * change, plus the alert's own figures for a richer card.
 */
class AssetAlertRaised extends Notification implements ShouldQueue
{
    use InteractsWithQueue, Queueable, SerializesModels;

    public const REASON_RAISED = 'raised';

    public const REASON_ESCALATED = 'escalated';

    public function __construct(
        public AssetAlert $alert,
        public string $reason = self::REASON_RAISED,
    ) {}

    /**
     * @return array<int, string>
     */
    public function via(object $notifiable): array
    {
        return ['database', 'mail'];
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(object $notifiable): array
    {
        $alert = $this->alert;

        return [
            'message' => $this->headline(),
            'notification_type' => 'asset_alert',
            'model_type' => $alert->id,
            'alert' => [
                'id' => $alert->id,
                'asset_id' => $alert->asset_id,
                'asset_name' => $alert->asset?->name,
                'portfolio_id' => $alert->portfolio_id,
                'type' => $alert->type,
                'metric' => $alert->metric,
                'severity' => $alert->severity,
                'status' => $alert->status,
                'achievement_rate' => $alert->achievement_rate === null ? null : (float) $alert->achievement_rate,
                'realised' => $alert->realised === null ? null : (float) $alert->realised,
                'expected' => $alert->expected === null ? null : (float) $alert->expected,
                'window_start' => $alert->window_start?->format('Y-m-d'),
                'window_end' => $alert->window_end?->format('Y-m-d'),
                'last_measured_on' => $alert->last_measured_on?->format('Y-m-d'),
                'reason' => $this->reason,
            ],
        ];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $alert = $this->alert;

        $mail = (new MailMessage)
            ->subject($this->headline())
            ->line($this->headline());

        if ($alert->type === AssetAlert::TYPE_UNDERPERFORMANCE) {
            $mail->line(sprintf(
                'Achievement rate: %s%% over %s to %s (%d days reported).',
                $alert->achievement_rate === null ? 'n/a' : (float) $alert->achievement_rate,
                $alert->window_start?->format('Y-m-d') ?? 'n/a',
                $alert->window_end?->format('Y-m-d') ?? 'n/a',
                (int) $alert->days_covered
            ));
            $mail->line(sprintf(
                'Realised %s against an expected %s.',
                $alert->realised === null ? 'n/a' : (float) $alert->realised,
                $alert->expected === null ? 'n/a' : (float) $alert->expected
            ));
        } else {
            $mail->line(sprintf(
                'Last measurement received on %s.',
                $alert->last_measured_on?->format('Y-m-d') ?? 'never'
            ));
        }

        return $mail;
    }

    /**
     * One sentence a fund manager can act on without opening anything.
     */
    private function headline(): string
    {
        $alert = $this->alert;
        $asset = $alert->asset?->name ?? ('asset #'.$alert->asset_id);
        $verb = $this->reason === self::REASON_ESCALATED ? 'escalated to' : 'raised';

        if ($alert->type === AssetAlert::TYPE_MISSING_DATA) {
            return sprintf('%s: no measurement reported (%s %s).', $asset, $verb, $alert->severity);
        }

        return sprintf(
            '%s: %s at %s%% of target (%s %s).',
            $asset,
            (string) $alert->metric,
            $alert->achievement_rate === null ? 'n/a' : (float) $alert->achievement_rate,
            $verb,
            $alert->severity
        );
    }

    public function failed(?\Throwable $exception = null): void
    {
        Log::error('AssetAlertRaised notification failed.', [
            'alert_id' => $this->alert->id ?? null,
            'exception' => $exception?->getMessage() ?? 'unknown error',
        ]);
    }
}
