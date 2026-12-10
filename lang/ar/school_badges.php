<?php

return [
    'attributes' => [
        'note' => 'ملاحظة للمعلم',
        'reason' => 'سبب السحب',
        'student' => 'الطالب',
        'excellence_reason' => 'سبب التميّز',
        'pledge' => 'التعهّد بخلوّ الصورة من وجوه أشخاص حقيقيين',
    ],
    'image' => [
        'format' => 'الصورة لازم تكون PNG أو SVG.',
        'too_big' => 'حجم الصورة لازم يكون 500 كيلوبايت أو أقل.',
    ],
    'upload_policies' => [
        'none' => 'لا يرفع المعلمون',
        'with_approval' => 'يرفعون باعتمادي',
        'free' => 'يرفعون بلا اعتماد',
    ],
    'issue_policies' => [
        'teacher_free' => 'المعلم بلا اعتماد',
        'teacher_with_approval' => 'المعلم باعتمادي',
        'admin_only' => 'الإدارة فقط',
    ],
    'types' => [
        'level_completion' => 'إتمام مستوى',
        'course_completion' => 'إتمام كورس',
        'excellence' => 'تميّز',
    ],
    'triggers' => [
        'level_completion' => 'تلقائيًا حين يتقن الطالب نواتج المستوى أو المرحلة',
        'course_completion' => 'تلقائيًا عند إتمام آخر مستوى أو مرحلة في الكورس',
        'excellence' => 'يدويًا لطالب أظهر تميّزًا في مهارة أو سلوك تعلّمي',
    ],
    'titles' => [
        'level_completion' => 'شهادة إتمام مستوى',
        'stage_completion' => 'شهادة إتمام مرحلة',
        'course_completion' => 'شهادة إتمام كورس',
        'excellence' => 'شهادة تميّز',
    ],
    'descriptions' => [
        'level' => 'أتمّ منهج :course · :level بإتقان',
        'course' => 'أتمّ كورس :course كاملًا بإتقان',
    ],
    'statuses' => [
        'new' => 'جديدة',
        'downloaded' => 'حُمّلت',
        'shared' => 'شوركت',
        'revoked' => 'مسحوبة',
    ],
    'issuers' => [
        'system' => 'النظام',
        'teacher' => 'المعلم',
        'admin' => 'الإدارة',
    ],
    'color_schemes' => [
        'navy_gold' => 'كحلي وذهبي',
        'bariq' => 'ألوان بارق',
        'school' => 'ألوان المدرسة',
    ],
    'template' => [
        'principal' => 'مدير المدرسة',
        'group_teacher' => 'معلم المجموعة',
        'attestation' => 'تشهد :school بأن',
    ],
    'template_attributes' => [
        'color_scheme' => 'اللون',
        'school_display_name' => 'اسم المدرسة في الشهادة',
        'signatory_1.title' => 'صفة الموقّع الأول',
        'signatory_1.name' => 'اسم الموقّع الأول',
        'signatory_2.title' => 'صفة الموقّع الثاني',
        'signatory_2.name' => 'اسم الموقّع الثاني',
    ],
    'export' => [
        'sheet' => 'الشهادات',
        'student' => 'الطالب',
        'group' => 'المجموعة',
        'type' => 'النوع',
        'title' => 'الشهادة',
        'description' => 'الوصف',
        'date' => 'التاريخ',
        'status' => 'الحالة',
        'issued_by' => 'أصدرها',
    ],
    'notifications' => [
        'badge_approved' => 'اعتُمدت شارتك «:name» وأصبحت متاحة للمنح.',
        'badge_rejected' => 'رُدّت شارتك «:name» بملاحظة؛ عدّلها وأعد رفعها.',
        'certificate_approved' => 'اعتُمدت شهادة التميّز للطالب :student.',
        'certificate_rejected' => 'رُدّت شهادة التميّز للطالب :student بملاحظة.',
    ],
];
