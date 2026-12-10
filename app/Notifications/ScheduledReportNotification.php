<?php

namespace App\Notifications;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * A scheduled school report, attached as PDF or XLSX.
 */
class ScheduledReportNotification extends Notification implements ShouldQueue
{
    use Queueable;

    public function __construct(
        public readonly string $title,
        public readonly string $filtersLabel,
        public readonly string $schoolName,
        public readonly string $content,
        public readonly string $filename,
        public readonly string $mime,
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
            ->subject(__('mail.scheduled_report.subject', ['report' => $this->title, 'school' => $this->schoolName]))
            ->greeting(__('mail.scheduled_report.greeting'))
            ->line(__('mail.scheduled_report.intro', ['report' => $this->title]))
            ->line($this->filtersLabel)
            ->attachData(base64_decode($this->content), $this->filename, ['mime' => $this->mime]);
    }
}
