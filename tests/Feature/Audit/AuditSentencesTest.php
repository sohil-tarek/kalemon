<?php

namespace Tests\Feature\Audit;

use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Lang;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Every audit action the code records must have a readable sentence in Arabic and English,
 * otherwise the audit log shows the raw key (e.g. "content.unit_deleted").
 */
class AuditSentencesTest extends TestCase
{
    private const CONTENT_MODELS = ['division', 'unit', 'unit_outcome', 'lesson', 'lesson_outcome', 'element', 'vocabulary_item'];

    private const CONTENT_EVENTS = ['created', 'updated', 'archived', 'restored', 'deleted', 'reordered'];

    #[Test]
    public function every_recorded_action_has_a_sentence_in_both_languages(): void
    {
        $actions = [];

        foreach (File::allFiles(app_path()) as $file) {
            preg_match_all("/Audit::record\\(\\s*'([a-z_.]*[a-z_])'(?!\\.)/", $file->getContents(), $matches);
            array_push($actions, ...$matches[1]);
        }

        // ContentEditor builds its actions: content.<model>_<event>.
        foreach (self::CONTENT_MODELS as $model) {
            foreach (self::CONTENT_EVENTS as $event) {
                $actions[] = "content.{$model}_{$event}";
            }
        }

        $this->assertGreaterThan(80, count(array_unique($actions)));

        foreach (array_unique($actions) as $action) {
            foreach (['ar', 'en'] as $locale) {
                $this->assertTrue(Lang::has("audit.{$action}", $locale, false), "Missing {$locale} audit sentence for {$action}.");
            }
        }
    }
}
