<?php

namespace App\Notifications;

use App\Models\User;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Facades\URL;

/**
 * Asks a guardian added by a school to confirm their (usually personal) email address. Until
 * then the account is «بانتظار تأكيد البريد» and cannot log in.
 */
class VerifyGuardianEmail extends Notification implements ShouldQueue
{
    use Queueable;

    public function __construct(public readonly string $schoolName) {}

    /**
     * @return list<string>
     */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)
            ->subject(__('mail.verify_guardian.subject'))
            ->greeting(__('mail.verify_guardian.greeting'))
            ->line(__('mail.verify_guardian.intro', ['school' => $this->schoolName]))
            ->action(__('mail.verify_guardian.action'), self::url($notifiable))
            ->line(__('mail.verify_guardian.expiry', ['days' => 7]));
    }

    /**
     * A signed link (relative signature, so it survives proxies / https termination).
     */
    public static function url(User $user): string
    {
        return url(URL::temporarySignedRoute('v1.portal.auth.verify-email', now()->addDays(7), [
            'user' => $user->id,
            'hash' => sha1(strtolower($user->email)),
        ], absolute: false));
    }
}
