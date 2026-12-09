<?php

return [
    'attributes' => [
        'name_ar' => 'badge name',
        'name_en' => 'badge name (English)',
        'message_ar' => 'badge message',
        'message_en' => 'badge message (English)',
        'image_url' => 'badge image',
        'type' => 'badge type',
        'visibility' => 'badge visibility',
        'visibility.*' => 'badge visibility',
        'status' => 'badge status',
    ],
    'name_taken' => 'A badge with this name already exists in the library.',
    'visibility_required' => 'Pick at least one place where the badge shows.',
    'status_endpoint' => 'Change the status with the disable / activate action.',
    'image' => [
        'format' => 'The image must be a PNG or SVG file.',
        'too_big' => 'The image must be 2 MB or smaller.',
        'not_square' => 'The image must be square (width = height).',
        'too_small' => 'The image must be at least :min×:min pixels.',
        'unreadable' => 'The image size could not be read.',
        'unsafe_svg' => 'The SVG file contains scripts or links that are not allowed.',
    ],
];
