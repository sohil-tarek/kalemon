<?php

namespace App\Notifications;

use App\Models\SchoolBadge;
use Illuminate\Notifications\Notification;

/**
 * Tells a teacher the school approved or rejected the badge they uploaded (in-app; listed later on
 * /school/notifications).
 */
class BadgeDecisionNotification extends Notification
{
    public function __construct(public readonly SchoolBadge $badge, public readonly string $decision) {}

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
            'kind' => 'badge_'.$this->decision,
            'institution_id' => $this->badge->institution_id,
            'badge_id' => 's'.$this->badge->id,
            'badge_name' => $this->badge->name,
            'note' => $this->badge->rejection_note,
            'message' => __('school_badges.notifications.badge_'.$this->decision, ['name' => $this->badge->name]),
        ];
    }
}
