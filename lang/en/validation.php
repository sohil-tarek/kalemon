<?php

/*
| Custom English messages; Laravel's built-in English validation messages cover the rest.
*/
return [
    'custom' => [
        'unit_outcome_uid' => ['same_unit' => 'The unit outcome must belong to this lesson\'s unit.'],
        'lesson_outcome_uid' => ['same_lesson' => 'The lesson outcome must belong to this lesson.'],
        'vocabulary_item_uids' => ['same_division' => 'Vocabulary must come from this lesson\'s level list.'],
        'school_id' => ['same_institution' => 'school_id and institution_id must be the same school.'],
    ],
];
