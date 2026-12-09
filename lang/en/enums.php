<?php

return [
    'user_type' => [
        'platform' => 'Platform',
        'school' => 'School',
        'learner' => 'Learner',
        'guardian' => 'Guardian',
    ],
    'platform_role' => [
        'owner' => 'Platform owner',
        'central_content_editor' => 'Central content editor',
        'technical_support' => 'Technical support',
        'platform_analytics' => 'Platform analytics',
    ],
    'user_status' => [
        'invited' => 'Invited',
        'active' => 'Active',
        'suspended' => 'Suspended',
    ],
    'institution_status' => [
        'active' => 'Active',
        'trial' => 'Trial',
        'suspended' => 'Suspended',
    ],
    'institution_role' => [
        'school_admin' => 'School admin',
        'teacher' => 'Teacher',
    ],
    'invitee_type' => [
        'platform_user' => 'Platform team member',
        'school_admin' => 'School admin',
        'teacher' => 'Teacher',
        'learner' => 'Learner',
        'guardian' => 'Guardian',
    ],
    'invitation_status' => [
        'pending' => 'Pending',
        'accepted' => 'Accepted',
        'expired' => 'Expired',
        'revoked' => 'Revoked',
    ],
    'learner_status' => [
        'active' => 'Active',
        'pending_invite' => 'Invitation pending',
        'inactive' => 'Inactive',
        'suspended' => 'Suspended',
    ],
    'teaching_mode' => [
        'self_paced' => 'Self-paced',
        'in_class' => 'In class',
        'hybrid' => 'Hybrid',
    ],
    'enrollment_status' => [
        'active' => 'Active',
        'archived' => 'Archived',
    ],
    'course_category' => [
        'children_only' => 'Children only',
        'all_ages' => 'All ages',
        'adults' => 'Adults',
    ],
    'division_type' => [
        'levels' => 'Levels',
        'grades' => 'Grades',
        'stages' => 'Stages',
        'custom' => 'Custom',
    ],
    'course_status' => [
        'available' => 'Available',
        'under_construction' => 'Under construction',
        'archived' => 'Archived',
    ],
    'version_status' => [
        'draft' => 'Draft',
        'published' => 'Published',
        'archived' => 'Archived',
    ],
    'version_source' => [
        'manual' => 'Manual',
        'excel_import' => 'Excel import',
    ],
    'active_status' => [
        'active' => 'Active',
        'archived' => 'Archived',
    ],
    'content_status' => [
        'draft' => 'Draft',
        'published' => 'Published',
        'archived' => 'Archived',
    ],
    'change_state' => [
        'unchanged' => 'Unchanged',
        'added' => 'Added',
        'modified' => 'Modified',
    ],
    'lesson_function' => [
        'core' => 'Core',
        'enrichment' => 'Enrichment',
    ],
    'element_phase' => [
        'warm_up' => 'Warm-up',
        'presentation' => 'Presentation',
        'practice' => 'Practice',
        'application' => 'Application',
        'closure' => 'Closure',
    ],
    'media_kind' => [
        'image' => 'Image',
        'audio' => 'Audio',
        'video' => 'Video',
        'transcript' => 'Transcript',
        'xlsx' => 'Excel file',
    ],
    'external_provider' => [
        'youtube' => 'YouTube',
        'vimeo' => 'Vimeo',
    ],
    'field_data_kind' => [
        'url' => 'URL',
        'text' => 'Text',
        'rich_text' => 'Rich text',
        'image' => 'Image',
        'image_text' => 'Image and text',
        'audio_file' => 'Audio file',
        'transcript_file' => 'Transcript file',
        'duration' => 'Duration',
        'bank_items' => 'Bank items',
        'number' => 'Number',
        'language_list' => 'Language list',
    ],
    'proposal_status' => [
        'pending' => 'Pending',
        'approved' => 'Approved',
        'rejected' => 'Rejected',
    ],
    'question_type' => [
        'multiple_choice' => 'Multiple choice',
        'audio_discrimination' => 'Audio discrimination',
        'true_false' => 'True / false',
        'ordering' => 'Ordering',
        'matching' => 'Matching',
        'voice_recording' => 'Voice recording',
    ],
    'exam_scope' => [
        'lesson' => 'Lesson',
        'unit' => 'Unit',
        'division' => 'Division',
    ],
    'exam_selection' => [
        'auto_by_outcomes' => 'Auto by outcomes',
        'manual' => 'Manual',
    ],
    'school_request_type' => [
        'content_report' => 'Content report',
        'seats' => 'Seats',
        'support' => 'Support',
    ],
    'school_request_status' => [
        'open' => 'Open',
        'done' => 'Done',
        'rejected' => 'Rejected',
    ],
    'ticket_status' => [
        'open' => 'Open',
        'closed' => 'Closed',
    ],
    'import_goal' => [
        'create_course' => 'Create course',
        'update_course' => 'Update course',
    ],
    'import_status' => [
        'uploaded' => 'Uploaded',
        'validated' => 'Validated',
        'failed_validation' => 'Failed validation',
        'imported' => 'Imported',
    ],
    'audit_category' => [
        'content' => 'Content',
        'institutions' => 'Institutions',
        'access' => 'Access',
        'team' => 'Team',
    ],
    'badge_type' => [
        'effort' => 'Effort',
        'learning_behavior' => 'Learning behavior',
        'completion' => 'Completion',
    ],
    'badge_status' => [
        'draft' => 'Draft',
        'active' => 'Active',
        'disabled' => 'Disabled',
    ],
    'badge_visibility' => [
        'bareq' => 'Bareq',
        'levels' => 'Levels',
        'k12' => 'K-12',
        'manabet' => 'Manabet',
        'noor' => 'Noor',
    ],
    'portal_role' => [
        'school_admin' => 'School admin',
        'teacher' => 'Teacher',
        'guardian' => 'Guardian',
        'student' => 'Student',
    ],
];
