<?php

/*
| Messages for lesson element `data` (the content type's fields).
*/
return [
    'unknown_key' => 'The key ":key" is not a field of the content type ":type". Allowed keys: :keys.',
    'data_not_object' => 'data must be an object whose keys are the content type\'s fields: :keys.',
    'widget_invalid' => '":key" must be a valid .zip widget (no unsafe paths, up to 500 files and 100 MB uncompressed).',
    'widget_needs_index' => '":key" zip must contain an index.html file to view the widget.',
    'shape' => [
        'url' => '":key" must be a full URL starting with http:// or https:// (up to 500 characters).',
        'text' => '":key" must be text (up to 5000 characters).',
        'rich_text' => '":key" must be formatted text (HTML/Markdown, up to 50000 characters).',
        'number' => '":key" must be a number.',
        'exam' => '":key" must be the id of an exam in this course.',
        'duration' => '":key" is the duration in seconds: a whole number from 0 to 86400.',
        'language_list' => '":key" must be a list of language codes, e.g. ["en","ms"] (each up to 10 characters).',
        'bank_items' => '":key" must be a list of question ids from this course\'s question bank, in order, e.g. [12, 15, 18], without repeats. (Vocabulary is linked with vocabulary_item_uids, not here.)',
        'image_text' => '":key" must be a list of cards, each {"image": image id or URL, "text": "…", "audio": audio id or URL} — image or text is required (up to 100 cards).',
        'image' => '":key" must be the id of an uploaded image (POST /platform/media with kind image) or a URL.',
        'video_file' => '":key" must be the id of an uploaded video file (POST /platform/media with kind video) or a URL.',
        'audio_file' => '":key" must be the id of an uploaded audio file (POST /platform/media with kind audio) or a URL.',
        'archive_file' => '":key" must be the id of an uploaded zip archive (POST /platform/media with kind archive) or a URL.',
        'transcript_file' => '":key" must be the id of an uploaded transcript file (POST /platform/media with kind transcript) or a URL.',
    ],
];
