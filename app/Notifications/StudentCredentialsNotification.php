<?php

namespace App\Notifications;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * Sent to a guardian when the school asks for it while adding a student: the student's login.
 */
class StudentCredentialsNotification extends Notification implements ShouldQueue
{
    use Queueable;

    public function __construct(
        public readonly string $studentName,
        public readonly string $email,
        #[\SensitiveParameter]
        public readonly string $password,
        public readonly string $schoolName,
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
        return (new MailMessage)
            ->subject(__('mail.student_credentials.subject', ['student' => $this->studentName]))
            ->greeting(__('mail.student_credentials.greeting'))
            ->line(__('mail.student_credentials.intro', ['student' => $this->studentName, 'school' => $this->schoolName]))
            ->line(__('mail.student_credentials.email', ['email' => $this->email]))
            ->line(__('mail.student_credentials.password', ['password' => $this->password]))
            ->action(__('mail.student_credentials.action'), rtrim(config('kalemon.portal_frontend_url'), '/').'/login')
            ->line(__('mail.student_credentials.keep_safe'));
    }
}
