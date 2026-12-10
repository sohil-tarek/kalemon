<?php

return [
    'attributes' => [
        'note' => 'note to the teacher',
        'reason' => 'revoke reason',
        'student' => 'student',
        'excellence_reason' => 'reason for excellence',
        'pledge' => 'pledge that the image shows no real people\'s faces',
    ],
    'image' => [
        'format' => 'The image must be PNG or SVG.',
        'too_big' => 'The image must be 500 KB or less.',
    ],
    'upload_policies' => [
        'none' => 'Teachers cannot upload',
        'with_approval' => 'Teachers upload, I approve',
        'free' => 'Teachers upload without approval',
    ],
    'issue_policies' => [
        'teacher_free' => 'Teacher, no approval',
        'teacher_with_approval' => 'Teacher, with my approval',
        'admin_only' => 'Administration only',
    ],
    'types' => [
        'level_completion' => 'Level completion',
        'course_completion' => 'Course completion',
        'excellence' => 'Excellence',
    ],
    'triggers' => [
        'level_completion' => 'Automatically when the student masters the level\'s outcomes',
        'course_completion' => 'Automatically after the last level of the course',
        'excellence' => 'By hand, for a student who excelled in a skill or learning behaviour',
    ],
    'titles' => [
        'level_completion' => 'Level Completion Certificate',
        'stage_completion' => 'Stage Completion Certificate',
        'course_completion' => 'Course Completion Certificate',
        'excellence' => 'Certificate of Excellence',
    ],
    'descriptions' => [
        'level' => 'Completed :course · :level with mastery',
        'course' => 'Completed the whole :course course with mastery',
    ],
    'statuses' => [
        'new' => 'New',
        'downloaded' => 'Downloaded',
        'shared' => 'Shared',
        'revoked' => 'Revoked',
    ],
    'issuers' => [
        'system' => 'System',
        'teacher' => 'Teacher',
        'admin' => 'Administration',
    ],
    'color_schemes' => [
        'navy_gold' => 'Navy & gold',
        'bariq' => 'Bareq colors',
        'school' => 'School colors',
    ],
    'template' => [
        'principal' => 'School principal',
        'group_teacher' => 'Group teacher',
        'attestation' => ':school certifies that',
    ],
    'template_attributes' => [
        'color_scheme' => 'color scheme',
        'school_display_name' => 'school name on the certificate',
        'signatory_1.title' => 'first signatory title',
        'signatory_1.name' => 'first signatory name',
        'signatory_2.title' => 'second signatory title',
        'signatory_2.name' => 'second signatory name',
    ],
    'export' => [
        'sheet' => 'Certificates',
        'student' => 'Student',
        'group' => 'Group',
        'type' => 'Type',
        'title' => 'Certificate',
        'description' => 'Description',
        'date' => 'Date',
        'status' => 'Status',
        'issued_by' => 'Issued by',
    ],
    'notifications' => [
        'badge_approved' => 'Your badge «:name» was approved and can now be awarded.',
        'badge_rejected' => 'Your badge «:name» was sent back with a note; edit and resubmit it.',
        'certificate_approved' => 'The excellence certificate for :student was approved.',
        'certificate_rejected' => 'The excellence certificate for :student was sent back with a note.',
    ],
];
