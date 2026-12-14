<?php

/**
 * School settings screen. The timezone list and the logo limits are the only source for the
 * dropdown and the upload checks, so the client never hardcodes them.
 */
return [
    'timezones' => [
        ['value' => 'Asia/Kuala_Lumpur', 'label' => 'كوالالمبور'],
        ['value' => 'Asia/Riyadh', 'label' => 'الرياض'],
        ['value' => 'Africa/Cairo', 'label' => 'القاهرة'],
        ['value' => 'Asia/Dubai', 'label' => 'دبي'],
        ['value' => 'Europe/London', 'label' => 'لندن'],
    ],

    'logo' => [
        'disk' => 'local',
        'max_bytes' => 1024 * 1024,
        'min_png_px' => 128,
        'square_tolerance' => 0.02,
    ],
];
