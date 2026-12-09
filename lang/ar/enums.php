<?php

return [
    'user_type' => [
        'platform' => 'منصة',
        'school' => 'مدرسة',
        'learner' => 'متعلم',
        'guardian' => 'ولي أمر',
    ],
    'platform_role' => [
        'owner' => 'مالكة المنصة',
        'central_content_editor' => 'محرر محتوى مركزي',
        'technical_support' => 'دعم فني',
        'platform_analytics' => 'إحصاءات المنصة',
    ],
    'user_status' => [
        'invited' => 'مدعو',
        'active' => 'نشط',
        'suspended' => 'موقوف',
    ],
    'institution_status' => [
        'active' => 'نشطة',
        'trial' => 'تجريبية',
        'suspended' => 'معلّقة',
    ],
    'institution_role' => [
        'school_admin' => 'مدير المدرسة',
        'teacher' => 'معلّم',
    ],
    'invitee_type' => [
        'platform_user' => 'عضو فريق المنصة',
        'school_admin' => 'مدير مدرسة',
        'teacher' => 'معلّم',
        'learner' => 'متعلّم',
        'guardian' => 'ولي أمر',
    ],
    'invitation_status' => [
        'pending' => 'بانتظار القبول',
        'accepted' => 'مقبولة',
        'expired' => 'منتهية',
        'revoked' => 'ملغاة',
    ],
    'learner_status' => [
        'active' => 'نشط',
        'pending_invite' => 'لم يقبل الدعوة',
        'inactive' => 'غير نشط',
        'suspended' => 'موقوف',
    ],
    'teaching_mode' => [
        'self_paced' => 'ذاتي',
        'in_class' => 'داخل الفصل',
        'hybrid' => 'هجين',
    ],
    'enrollment_status' => [
        'active' => 'نشط',
        'archived' => 'مؤرشف',
    ],
    'course_category' => [
        'children_only' => 'أطفال فقط',
        'all_ages' => 'كل الأعمار',
        'adults' => 'بالغون',
    ],
    'division_type' => [
        'levels' => 'مستويات',
        'grades' => 'صفوف',
        'stages' => 'مراحل',
        'custom' => 'مخصص',
    ],
    'course_status' => [
        'available' => 'متاح',
        'under_construction' => 'قيد البناء',
        'archived' => 'مؤرشف',
    ],
    'version_status' => [
        'draft' => 'مسودة',
        'published' => 'منشور',
        'archived' => 'مؤرشف',
    ],
    'version_source' => [
        'manual' => 'يدوي',
        'excel_import' => 'رفع من إكسل',
    ],
    'active_status' => [
        'active' => 'نشط',
        'archived' => 'مؤرشف',
    ],
    'content_status' => [
        'draft' => 'مسودة',
        'published' => 'منشور',
        'archived' => 'مؤرشف',
    ],
    'change_state' => [
        'unchanged' => 'بلا تغيير',
        'added' => 'مضاف',
        'modified' => 'معدّل',
    ],
    'lesson_function' => [
        'core' => 'أساسي',
        'enrichment' => 'توسيعي',
    ],
    'element_phase' => [
        'warm_up' => 'تمهيد',
        'presentation' => 'عرض',
        'practice' => 'تدريب',
        'application' => 'تطبيق',
        'closure' => 'ختام',
    ],
    'media_kind' => [
        'image' => 'صورة',
        'audio' => 'صوت',
        'video' => 'فيديو',
        'transcript' => 'تفريغ نصي',
        'xlsx' => 'ملف إكسل',
    ],
    'external_provider' => [
        'youtube' => 'يوتيوب',
        'vimeo' => 'فيميو',
    ],
    'field_data_kind' => [
        'url' => 'رابط',
        'text' => 'نص',
        'rich_text' => 'نص منسّق',
        'image' => 'صورة',
        'image_text' => 'صورة ونص',
        'audio_file' => 'ملف صوتي',
        'transcript_file' => 'ملف تفريغ',
        'duration' => 'مدة',
        'bank_items' => 'عناصر من البنك',
        'number' => 'رقم',
        'language_list' => 'قائمة لغات',
    ],
    'proposal_status' => [
        'pending' => 'قيد المراجعة',
        'approved' => 'مقبول',
        'rejected' => 'مرفوض',
    ],
    'question_type' => [
        'multiple_choice' => 'اختيار من متعدد',
        'audio_discrimination' => 'تمييز سمعي',
        'true_false' => 'صح أو خطأ',
        'ordering' => 'ترتيب',
        'matching' => 'توصيل',
        'voice_recording' => 'تسجيل صوتي',
    ],
    'exam_scope' => [
        'lesson' => 'درس',
        'unit' => 'وحدة',
        'division' => 'مستوى',
    ],
    'exam_selection' => [
        'auto_by_outcomes' => 'سحب تلقائي حسب النواتج',
        'manual' => 'اختيار يدوي',
    ],
    'school_request_type' => [
        'content_report' => 'بلاغ محتوى',
        'seats' => 'مقاعد',
        'support' => 'دعم',
    ],
    'school_request_status' => [
        'open' => 'مفتوحة',
        'done' => 'منتهية',
        'rejected' => 'مرفوضة',
    ],
    'ticket_status' => [
        'open' => 'مفتوحة',
        'closed' => 'مغلقة',
    ],
    'import_goal' => [
        'create_course' => 'إنشاء كورس',
        'update_course' => 'تحديث كورس',
    ],
    'import_status' => [
        'uploaded' => 'مرفوع',
        'validated' => 'تم التحقق',
        'failed_validation' => 'فشل التحقق',
        'imported' => 'تم الاستيراد',
    ],
    'audit_category' => [
        'content' => 'المحتوى',
        'institutions' => 'المؤسسات',
        'access' => 'وصول',
        'team' => 'الفريق',
    ],
    'badge_type' => [
        'effort' => 'جهد',
        'learning_behavior' => 'سلوك تعلّمي',
        'completion' => 'إتمام',
    ],
    'badge_status' => [
        'draft' => 'مسودة',
        'active' => 'متاحة',
        'disabled' => 'موقوفة',
    ],
    'badge_visibility' => [
        'bareq' => 'بارق',
        'levels' => 'المستويات',
        'k12' => 'K-12',
        'manabet' => 'منابت',
        'noor' => 'نور',
    ],
    'portal_role' => [
        'school_admin' => 'مدير المدرسة',
        'teacher' => 'معلّم',
        'guardian' => 'ولي أمر',
        'student' => 'طالب',
    ],
];
