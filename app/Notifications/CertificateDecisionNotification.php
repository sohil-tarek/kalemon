<?php

namespace App\Notifications;

use App\Models\Certificate;
use Illuminate\Notifications\Notification;

/**
 * Tells a teacher the school approved or rejected a certificate they issued (in-app).
 */
class CertificateDecisionNotification extends Notification
{
    public function __construct(public readonly Certificate $certificate, public readonly string $decision) {}

    /**
     * @return list<string>
     */
    public function via(object $notifiable): array
    {
        return ['database'];
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(object $notifiable): array
    {
        return [
            'kind' => 'certificate_'.$this->decision,
            'institution_id' => $this->certificate->institution_id,
            'certificate_id' => $this->certificate->id,
            'student_name' => $this->certificate->student_name,
            'note' => $this->certificate->rejection_note,
            'message' => __('school_badges.notifications.certificate_'.$this->decision, ['student' => $this->certificate->student_name]),
        ];
    }
}
