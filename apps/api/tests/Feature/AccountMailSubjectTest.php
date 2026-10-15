<?php

namespace Tests\Feature;

use App\Models\User;
use App\Notifications\sendEmailNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Account e-mails carry the application name in their subject, once.
 */
class AccountMailSubjectTest extends TestCase
{
    use RefreshDatabase;

    public function test_account_mail_subjects_carry_the_app_name_prefix(): void
    {
        config(['app.name' => 'Acme']);
        $user = User::factory()->create();

        $block = (new sendEmailNotification('account_blocked', $user, 'http://x', 'fr'))->toMail($user);
        $unblock = (new sendEmailNotification('unaccount_blocked', $user, 'http://x', 'fr'))->toMail($user);
        $otp = (new sendEmailNotification('otpz', $user, 'http://x', 'fr', '12345'))->toMail($user);

        $this->assertSame('Acme - '.__('email.account_blocked_title'), $block->subject);
        // The unblock type used to fall through to the generic subject.
        $this->assertSame('Acme - '.__('email.account_unblocked_title'), $unblock->subject);
        // Already named after the app: no double prefix.
        $this->assertStringStartsNotWith('Acme - ', $otp->subject);
        $this->assertStringEndsWith('Acme', $otp->subject);
    }
}
