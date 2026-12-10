<?php

return [
    'invitation' => [
        'subject' => 'دعوة للانضمام إلى :app',
        'greeting' => 'مرحبًا،',
        'intro' => 'تمت دعوتك للانضمام إلى :app بصفة :role.',
        'action' => 'قبول الدعوة',
        'expires' => 'تنتهي صلاحية هذا الرابط في :date.',
    ],
    'student_credentials' => [
        'subject' => 'بيانات دخول :student على كلمن',
        'greeting' => 'مرحبًا،',
        'intro' => 'أضافت :school الطالب :student على كلمن. هذه بيانات دخوله:',
        'email' => 'البريد الإلكتروني: :email',
        'password' => 'كلمة المرور: :password',
        'action' => 'الدخول إلى كلمن',
        'keep_safe' => 'احتفظ بهذه البيانات في مكان آمن.',
    ],
    'verify_guardian' => [
        'subject' => 'أكّد بريدك على كلمن',
        'greeting' => 'مرحبًا،',
        'intro' => 'أنشأت :school حسابًا لك على كلمن لمتابعة أبنائك. أكّد بريدك الإلكتروني لتفعيل الحساب.',
        'action' => 'تأكيد البريد',
        'expiry' => 'الرابط صالح لمدة :days أيام.',
    ],
    'scheduled_report' => [
        'subject' => ':report — :school',
        'greeting' => 'مرحبًا،',
        'intro' => 'مرفق تقرير «:report» المجدول.',
    ],
];
