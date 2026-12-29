<?php

/*
 * Minimal mail config — added 2026-12-28 specifically for the new Knowledge
 * Graph sync-health alert (App\Services\Graph\GraphSyncAlertNotifier). This
 * app had no config/mail.php at all before (confirmed via grep: zero prior
 * Mail::/Mailable usage anywhere), so this is the standard Laravel skeleton
 * trimmed to just the smtp mailer actually used, not a full restore.
 */
return [
    'default' => env('MAIL_MAILER', 'smtp'),

    'mailers' => [
        'smtp' => [
            'transport'  => 'smtp',
            'host'       => env('MAIL_HOST', 'smtp.gmail.com'),
            'port'       => env('MAIL_PORT', 587),
            'encryption' => env('MAIL_ENCRYPTION', 'tls'),
            'username'   => env('MAIL_USERNAME'),
            'password'   => env('MAIL_PASSWORD'),
            'timeout'    => null,
        ],

        'log' => [
            'transport' => 'log',
            'channel'   => env('MAIL_LOG_CHANNEL'),
        ],

        'array' => [
            'transport' => 'array',
        ],
    ],

    'from' => [
        'address' => env('MAIL_FROM_ADDRESS', 'trizinnovation2018@gmail.com'),
        'name'    => env('MAIL_FROM_NAME', 'HP Enterprise Brain'),
    ],
];
