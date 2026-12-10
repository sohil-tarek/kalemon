<?php

namespace App\Support;

use App\Models\Certificate;
use App\Services\Reports\ReportExporter;

/**
 * The JSON shape of a certificate for the school list, the preview panel, guardians and the
 * public share page (`$public` hides everything but what is printed).
 */
class CertificatePresenter
{
    /**
     * @return array<string, mixed>
     */
    public static function row(Certificate $c, bool $full = false, bool $public = false): array
    {
        $printed = [
            'type' => $c->type,
            'type_label' => __('school_badges.types.'.$c->type),
            'title' => $c->title,
            'description' => $c->description,
            'student_name' => $c->student_name,
            'issued_at' => $c->issued_at?->toIso8601String(),
            'template' => $full || $public ? $c->template : null,
        ];

        if ($public) {
            return ['type' => 'certificates', 'id' => (string) $c->id, 'attributes' => $printed];
        }

        return [
            'type' => 'certificates',
            'id' => (string) $c->id,
            'attributes' => [
                ...$printed,
                'student' => ['id' => $c->learner_id, 'name' => $c->student_name],
                'group' => $c->learner_group_id === null && $c->group_name === null ? null : ['id' => $c->learner_group_id, 'name' => $c->group_name],
                'course_id' => $c->course_id,
                'status' => $c->revoked_at !== null ? 'revoked' : $c->status,
                'issued_by' => $c->issued_by_type,
                'issuer_name' => $c->issuer?->name,
                'approval_status' => $c->approval_status,
                'rejection_note' => $c->rejection_note,
                'revoked_at' => $c->revoked_at?->toIso8601String(),
                'revoke_reason' => $c->revoke_reason,
                'share_url' => $c->shareUrl(),
                'pdf_available' => ReportExporter::pdfAvailable(),
                'created_at' => $c->created_at?->toIso8601String(),
            ],
        ];
    }
}
