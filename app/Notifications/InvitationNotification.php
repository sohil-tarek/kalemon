<?php

namespace App\Notifications;

use App\Enums\InviteeType;
use Carbon\CarbonInterface;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * The email that carries an invitation link.
 */
class InvitationNotification extends Notification implements ShouldQueue
{
    use Queueable;

    public function __construct(
        public readonly string $token,
        public readonly InviteeType $inviteeType,
        public readonly CarbonInterface $expiresAt,
    ) {}

    /**
     * @return list<string>
     */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $base = $this->inviteeType === InviteeType::PlatformUser ? config('kalemon.frontend_url') : config('kalemon.portal_frontend_url');
        $url = rtrim($base, '/').'/invitations/'.$this->token;

        return (new MailMessage)
            ->subject(__('mail.invitation.subject', ['app' => config('app.name')]))
            ->greeting(__('mail.invitation.greeting'))
            ->line(__('mail.invitation.intro', ['role' => $this->inviteeType->label(), 'app' => config('app.name')]))
            ->action(__('mail.invitation.action'), $url)
            ->line(__('mail.invitation.expires', ['date' => $this->expiresAt->toDateString()]));
    }
}
