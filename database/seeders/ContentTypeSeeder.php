<?php

namespace Database\Seeders;

use App\Enums\ActiveStatus;
use App\Enums\FieldDataKind;
use App\Models\ContentType;
use App\Models\User;
use Illuminate\Database\Seeder;

class ContentTypeSeeder extends Seeder
{
    /**
     * The six core content types (rule 17) plus the custom "picture story" type from the prototype.
     *
     * Each field: [field_key, Arabic name, data kind, required].
     */
    public function run(): void
    {
        $owner = User::query()->where('email', config('kalemon.owner.email'))->first();

        $types = [
            ['فيديو', 'ف', true, [
                ['video_url', 'رابط الفيديو', FieldDataKind::Url, true],
                ['transcript', 'ملف التفريغ', FieldDataKind::TranscriptFile, true],
                ['duration', 'المدة', FieldDataKind::Duration, false],
                ['support_languages', 'لغات الدعم', FieldDataKind::LanguageList, false],
            ]],
            ['مفردات', 'م', true, [
                ['items', 'المفردات من قائمة المستوى', FieldDataKind::BankItems, true],
                ['instructions', 'التعليمات', FieldDataKind::Text, false],
            ]],
            ['نمط لغوي', 'ن', true, [
                ['explanation', 'الشرح', FieldDataKind::RichText, true],
                ['examples', 'الأمثلة', FieldDataKind::ImageText, false],
            ]],
            ['تدريب', 'ت', true, [
                ['questions', 'أسئلة التدريب', FieldDataKind::BankItems, true],
                ['instructions', 'التعليمات', FieldDataKind::Text, false],
            ]],
            ['تحدّث', 'ح', true, [
                ['prompt', 'المهمة', FieldDataKind::Text, true],
                ['model_audio', 'التسجيل النموذجي', FieldDataKind::AudioFile, false],
            ]],
            ['اختبار', 'خ', true, [
                ['instructions', 'التعليمات', FieldDataKind::Text, false],
            ]],
            ['قصة مصوّرة', 'ق', false, [
                ['pages', 'الصفحات', FieldDataKind::ImageText, true],
                ['recording', 'التسجيل الصوتي', FieldDataKind::AudioFile, true],
                ['comprehension_questions', 'أسئلة الفهم', FieldDataKind::BankItems, false],
            ]],
        ];

        foreach ($types as [$name, $symbol, $isCore, $fields]) {
            $type = ContentType::query()->updateOrCreate(['symbol' => $symbol], [
                'name' => $name,
                'is_core' => $isCore,
                'status' => ActiveStatus::Active,
                'created_by' => $isCore ? null : $owner?->id,
            ]);

            foreach ($fields as $order => [$key, $fieldName, $kind, $required]) {
                $type->fields()->updateOrCreate(['field_key' => $key], [
                    'name' => $fieldName,
                    'data_kind' => $kind,
                    'is_required' => $required,
                    'sort_order' => $order + 1,
                ]);
            }
        }
    }
}
