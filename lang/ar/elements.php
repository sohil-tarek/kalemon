<?php

/*
| Messages for lesson element `data` (the content type's fields).
*/
return [
    'unknown_key' => 'المفتاح «:key» غير موجود في حقول النوع «:type». المفاتيح المسموحة: :keys.',
    'data_not_object' => 'الحقل data يجب أن يكون كائنًا (object) مفاتيحه هي حقول النوع: :keys.',
    'widget_invalid' => '«:key» يجب أن يكون ملف zip سليمًا (بدون مسارات غير آمنة، حتى 500 ملف و100 ميجابايت بعد فك الضغط).',
    'widget_needs_index' => '«:key» يجب أن يحتوي ملف الـ zip على index.html لعرض النشاط.',
    'shape' => [
        'url' => '«:key» يجب أن يكون رابطًا كاملًا يبدأ بـ http:// أو https:// (حتى 500 حرف).',
        'text' => '«:key» يجب أن يكون نصًا (حتى 5000 حرف).',
        'rich_text' => '«:key» يجب أن يكون نصًا منسّقًا (HTML/Markdown، حتى 50000 حرف).',
        'number' => '«:key» يجب أن يكون رقمًا.',
        'exam' => '«:key» يجب أن يكون رقم اختبار (id) من اختبارات هذا الكورس.',
        'duration' => '«:key» هي المدة بالثواني: عدد صحيح من 0 إلى 86400.',
        'language_list' => '«:key» يجب أن تكون قائمة رموز لغات، مثال: ["en","ms"] (كل رمز حتى 10 أحرف).',
        'bank_items' => '«:key» يجب أن تكون قائمة أرقام أسئلة (id) من بنك أسئلة هذا الكورس بالترتيب، مثال: [12, 15, 18]، بدون تكرار. (المفردات تُربط عبر vocabulary_item_uids وليس هنا.)',
        'image_text' => '«:key» يجب أن تكون قائمة بطاقات، كل بطاقة: {"image": رقم صورة أو رابط، "text": "نص"، "audio": رقم صوت أو رابط} — الصورة أو النص مطلوب (حتى 100 بطاقة).',
        'image' => '«:key» يجب أن يكون رقم صورة مرفوعة (id من POST /platform/media بنوع image) أو رابطًا.',
        'video_file' => '«:key» يجب أن يكون رقم ملف فيديو مرفوع (id من POST /platform/media بنوع video) أو رابطًا.',
        'audio_file' => '«:key» يجب أن يكون رقم ملف صوتي مرفوع (id من POST /platform/media بنوع audio) أو رابطًا.',
        'archive_file' => '«:key» يجب أن يكون رقم ملف أرشيف zip مرفوع (id من POST /platform/media بنوع archive) أو رابطًا.',
        'transcript_file' => '«:key» يجب أن يكون رقم ملف تفريغ مرفوع (id من POST /platform/media بنوع transcript) أو رابطًا.',
    ],
];
