<?php

use App\Services\Portal\SchoolPermissions as P;

/*
| Single source for the roles screen (الأدوار والتفويض): the role catalog, the permission
| groups, and the matrix cell for every role. The API reads only this file, so the catalog,
| the matrix and the assignment dialog cannot drift apart.
|
| `grants` is what a delegated key opens in the rest of the school portal. `roles.assign`
| is never in this list.
|
| Matrix levels: full · scoped · delegated · none.
*/

$cell = fn (string $coordinator, string $academic, string $stage, string $teacher): array => [
    'school_director' => 'full',
    'coordinator' => $coordinator,
    'academic_supervisor' => $academic,
    'stage_supervisor' => $stage,
    'teacher' => $teacher,
];

$permission = fn (string $key, string $label, array $grants, array $levels): array => [
    'key' => $key,
    'label' => $label,
    'grants' => $grants,
    'levels' => $levels,
];

return [
    'legend' => [
        ['level' => 'full', 'symbol' => '●', 'label' => 'صلاحية كاملة'],
        ['level' => 'scoped', 'symbol' => '◐', 'label' => 'في نطاقه فقط'],
        ['level' => 'delegated', 'symbol' => '○', 'label' => 'بتفويض من المدير'],
        ['level' => 'none', 'symbol' => '—', 'label' => 'لا توجد صلاحية'],
    ],

    'roles' => [
        'school_director' => [
            'stored' => 'school_admin',
            'label' => 'مدير المدرسة',
            'description' => 'كل صلاحيات المدرسة. الحساب بيتفتح من لوحة المنصة ومش بيتعدل من الشاشة دي.',
            'assignable' => false,
            'scope' => ['type' => 'school', 'multiple' => false, 'editable' => false],
        ],
        'coordinator' => [
            'stored' => 'coordinator',
            'label' => 'المنسق',
            'description' => 'نطاقه المدرسة كلها. الصلاحيات اللي يقدر يعملها بتتفوّض من المدير.',
            'assignable' => true,
            'scope' => ['type' => 'school', 'multiple' => false, 'editable' => false],
        ],
        'academic_supervisor' => [
            'stored' => 'academic_supervisor',
            'label' => 'المشرف الأكاديمي',
            'description' => 'منهج واحد أو أكتر. المتابعة والاعتماد جوه المناهج دي بس.',
            'assignable' => true,
            'scope' => ['type' => 'curriculum', 'multiple' => true, 'editable' => true],
        ],
        'stage_supervisor' => [
            'stored' => 'stage_supervisor',
            'label' => 'مشرف المرحلة',
            'description' => 'مرحلة واحدة أو أكتر. المتابعة جوه المراحل دي بس.',
            'assignable' => true,
            'scope' => ['type' => 'stage', 'multiple' => true, 'editable' => true],
        ],
        'teacher' => [
            'stored' => 'teacher',
            'label' => 'المعلم',
            'description' => 'يظهر في جدول الصلاحيات بس، ومش بيتسند من الشاشة دي.',
            'assignable' => false,
            'scope' => ['type' => 'school', 'multiple' => false, 'editable' => false],
        ],
    ],

    /*
    | Keys saved before this screen (the staff page) still open the same portal permissions.
    */
    'legacy' => [
        'manage_students' => 'students.manage',
        'manage_teachers' => 'staff.create',
        'manage_staff' => 'staff.create',
        'manage_parents' => 'parents.link',
        'imports' => 'students.manage',
        'groups' => 'groups.manage',
        'reports_sensitive' => 'reports',
        'report_schedules' => 'reports',
        'badges' => 'badges.grant_revoke',
        'certificates' => 'excellence_certificates',
        'audit_log' => 'audit_log',
        'school_settings' => 'school.settings',
        'approve_school_library' => 'library.approve_contributions',
        'schedule' => 'schedule.manage',
        'warnings' => 'followup_alerts',
        'message_parents' => 'parents.communicate',
    ],

    'groups' => [
        [
            'key' => 'accounts_groups',
            'label' => 'الحسابات والمجموعات',
            'permissions' => [
                $permission('students.manage', 'إضافة واستيراد طلاب وتعديل بياناتهم', [P::STUDENTS_CREATE, P::STUDENTS_UPDATE, P::STUDENTS_DISABLE, P::STUDENTS_DELETE, P::STUDENTS_IMPORT, P::STUDENTS_EXPORT], $cell('delegated', 'none', 'none', 'none')),
                $permission('staff.create', 'إضافة معلمين وموظفين', [P::TEACHERS_CREATE, P::STAFF_CREATE], $cell('delegated', 'none', 'none', 'none')),
                $permission('accounts.deactivate_archive_delete', 'تعطيل وأرشفة وحذف حسابات', [P::STUDENTS_DISABLE, P::STUDENTS_DELETE, P::TEACHERS_DISABLE, P::TEACHERS_DELETE, P::STAFF_DISABLE, P::STAFF_DELETE, P::PARENTS_DISABLE, P::PARENTS_DELETE, P::GROUPS_ARCHIVE, P::GROUPS_DELETE], $cell('delegated', 'none', 'none', 'none')),
                $permission('parents.link', 'ربط أولياء بطلاب', [P::PARENTS_CREATE, P::PARENTS_UPDATE], $cell('delegated', 'none', 'none', 'none')),
                $permission('groups.manage', 'المجموعات والنقل بين المجموعات', [P::GROUPS_VIEW, P::GROUPS_ASSIGN, P::GROUPS_CREATE, P::GROUPS_UPDATE, P::GROUPS_EXPORT], $cell('delegated', 'scoped', 'scoped', 'none')),
                $permission('courses.assign', 'إسناد الكورسات ونوع التعلم', [], $cell('delegated', 'scoped', 'none', 'none')),
                $permission('schedule.manage', 'جدول الحصص', [], $cell('delegated', 'scoped', 'scoped', 'none')),
            ],
        ],
        [
            'key' => 'teaching_content',
            'label' => 'التعليم والمحتوى',
            'permissions' => [
                $permission('remedial_tasks.schedule', 'جدول المهمات العلاجية', [], $cell('delegated', 'scoped', 'scoped', 'none')),
                $permission('lessons_exams.items', 'إضافة عناصر للدروس والامتحانات', [], $cell('delegated', 'scoped', 'scoped', 'scoped')),
                $permission('grading', 'التصحيح', [], $cell('delegated', 'scoped', 'scoped', 'scoped')),
                $permission('library.approve_contributions', 'اعتماد مساهمات المعلمين في مكتبة المدرسة', [], $cell('delegated', 'delegated', 'none', 'none')),
                $permission('teachers.supervise_grading_quality', 'متابعة المعلمين وجودة التصحيح', [P::REPORTS_TEACHERS], $cell('delegated', 'scoped', 'scoped', 'none')),
            ],
        ],
        [
            'key' => 'followup_communication',
            'label' => 'المتابعة والتواصل',
            'permissions' => [
                $permission('attendance', 'الحضور والغياب', [], $cell('delegated', 'scoped', 'scoped', 'scoped')),
                $permission('followup_alerts', 'تنبيهات المتابعة', [], $cell('delegated', 'scoped', 'scoped', 'scoped')),
                $permission('parents.communicate', 'التواصل مع أولياء الأمور', [], $cell('delegated', 'scoped', 'scoped', 'scoped')),
                $permission('badges.grant_revoke', 'منح ورفع الشارات', [P::BADGES_MANAGE, P::BADGES_APPROVE], $cell('delegated', 'delegated', 'delegated', 'none')),
                $permission('excellence_certificates', 'شهادات التفوق (إصدار واعتماد)', [P::CERTIFICATES_ISSUE, P::CERTIFICATES_APPROVE, P::CERTIFICATES_MANAGE], $cell('delegated', 'delegated', 'delegated', 'none')),
                $permission('reports', 'التقارير', [P::REPORTS_VIEW, P::REPORTS_TEACHERS, P::REPORTS_SCHEDULE], $cell('delegated', 'scoped', 'scoped', 'none')),
                $permission('data.export', 'تصدير البيانات', [P::STUDENTS_EXPORT, P::TEACHERS_EXPORT, P::STAFF_EXPORT, P::PARENTS_EXPORT, P::GROUPS_EXPORT], $cell('delegated', 'none', 'none', 'none')),
            ],
        ],
        [
            'key' => 'school_admin',
            'label' => 'إدارة المدرسة',
            'permissions' => [
                $permission('school.settings', 'إعدادات المدرسة والهوية', [P::SETTINGS_MANAGE], $cell('delegated', 'none', 'none', 'none')),
                $permission('roles.assign', 'إسناد الأدوار والتفويض', [], $cell('none', 'none', 'none', 'none')),
                $permission('audit_log', 'سجل التدقيق', [P::AUDIT_VIEW], $cell('delegated', 'none', 'none', 'none')),
            ],
        ],
    ],
];
