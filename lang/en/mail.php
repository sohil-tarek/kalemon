<?php

return [
    'invitation' => [
        'subject' => 'Your invitation to :app',
        'greeting' => 'Hello,',
        'intro' => 'You have been invited to join :app as :role.',
        'action' => 'Accept invitation',
        'expires' => 'This link expires on :date.',
    ],
    'student_credentials' => [
        'subject' => ':student\'s Kalemon login',
        'greeting' => 'Hello,',
        'intro' => ':school added :student to Kalemon. Here is the login:',
        'email' => 'Email: :email',
        'password' => 'Password: :password',
        'action' => 'Log in to Kalemon',
        'keep_safe' => 'Keep these details somewhere safe.',
    ],
    'verify_guardian' => [
        'subject' => 'Confirm your email on Kalemon',
        'greeting' => 'Hello,',
        'intro' => ':school created a Kalemon account for you to follow your children. Confirm your email to turn it on.',
        'action' => 'Confirm my email',
        'expiry' => 'The link works for :days days.',
    ],
    'scheduled_report' => [
        'subject' => ':report — :school',
        'greeting' => 'Hello,',
        'intro' => 'Attached is the scheduled «:report» report.',
    ],
];
