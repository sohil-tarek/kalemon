<?php

/*
| One readable sentence per audit action key, used by the audit-log screen and CSV export.
| :actor is the person who acted, :target is the row's target_label.
*/
return [
    'invitation.accepted' => ':actor قبل الدعوة',
    'user.two_factor_enabled' => ':actor فعّل التحقق بخطوتين',
    'user.two_factor_disabled' => ':actor أوقف التحقق بخطوتين',
    'team.member_invited' => ':actor دعا :target إلى فريق المنصة',
    'team.member_updated' => ':actor عدّل بيانات :target',
    'team.member_role_changed' => ':actor غيّر دور :target',
    'team.member_suspended' => ':actor أوقف حساب :target',
    'team.member_activated' => ':actor أعاد تفعيل حساب :target',
    'team.invitation_resent' => ':actor أعاد إرسال الدعوة إلى :target',
    'institution.created' => ':actor أنشأ مؤسسة :target',
    'institution.updated' => ':actor عدّل بيانات :target',
    'institution.suspended' => ':actor علّق :target',
    'institution.activated' => ':actor أعاد تفعيل :target',
    'institution.course_enabled' => ':actor فعّل كورسًا: :target',
    'institution.course_disabled' => ':actor أوقف كورسًا: :target',
    'institution.admin_invited' => ':actor دعا مديرًا لـ :target',
    'institution.admin_invitation_resent' => ':actor أعاد إرسال دعوة مدير :target',
    'learner.created' => ':actor أضاف المتعلم :target',
    'learner.updated' => ':actor عدّل بيانات :target',
    'learner.suspended' => ':actor أوقف :target',
    'learner.activated' => ':actor أعاد تفعيل :target',
    'learner.invitation_resent' => ':actor أعاد إرسال دعوة :target',
    'learner.enrolled' => ':actor سجّل :target',
    'learner.unenrolled' => ':actor ألغى تسجيل :target',
    'learner.data_exported' => ':actor صدّر بيانات :target',
    'course.created' => ':actor أنشأ الكورس :target',
    'course.updated' => ':actor عدّل الكورس :target',
    'course.visibility_changed' => ':actor غيّر ظهور الكورس :target',
    'axis.created' => ':actor أضاف المحور :target',
    'axis.updated' => ':actor عدّل المحور :target',
    'axis.archived' => ':actor أرشف المحور :target',
    'axis.restored' => ':actor أعاد المحور :target',
    'axis.deleted' => ':actor حذف المحور :target',
    'version.draft_started' => ':actor بدأ مسودة :target',
    'version.published' => ':actor نشر النسخة :target',
    'version.draft_discarded' => ':actor حذف المسودة :target',
];
