<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Default Mailer
    |--------------------------------------------------------------------------
    |
    | This option controls the default mailer that is used to send all email
    | messages unless another mailer is explicitly specified when sending
    | the message. All additional mailers can be configured within the
    | "mailers" array. Examples of each type of mailer are provided.
    |
    */

    'default' => env('MAIL_MAILER', 'log'),

    /*
    |--------------------------------------------------------------------------
    | Mailer Configurations
    |--------------------------------------------------------------------------
    |
    | Here you may configure all of the mailers used by your application plus
    | their respective settings. Several examples have been configured for
    | you and you are free to add your own as your application requires.
    |
    | Laravel supports a variety of mail "transport" drivers that can be used
    | when delivering an email. You may specify which one you're using for
    | your mailers below. You may also add additional mailers if needed.
    |
    | Supported: "smtp", "sendmail", "mailgun", "ses", "ses-v2",
    |            "postmark", "resend", "log", "array",
    |            "failover", "roundrobin"
    |
    */

    'mailers' => [

        'smtp' => [
            'transport' => 'smtp',
            'scheme' => env('MAIL_SCHEME'),
            'url' => env('MAIL_URL'),
            'host' => env('MAIL_HOST', '127.0.0.1'),
            'port' => env('MAIL_PORT', 2525),
            'username' => env('MAIL_USERNAME'),
            'password' => env('MAIL_PASSWORD'),
            'require_tls' => env('MAIL_REQUIRE_TLS', false),
            'timeout' => (int) (env('MAIL_TIMEOUT') ?: 15),
            'local_domain' => env('MAIL_EHLO_DOMAIN', parse_url((string) env('APP_URL', 'http://localhost'), PHP_URL_HOST)),
        ],

        'secondary' => [
            'transport' => 'smtp',
            'scheme' => env('MAIL_SECONDARY_SCHEME'),
            'host' => env('MAIL_SECONDARY_HOST', '127.0.0.1'),
            'port' => env('MAIL_SECONDARY_PORT', 2525),
            'username' => env('MAIL_SECONDARY_USERNAME'),
            'password' => env('MAIL_SECONDARY_PASSWORD'),
            'require_tls' => env('MAIL_SECONDARY_REQUIRE_TLS', false),
            'timeout' => (int) (env('MAIL_TIMEOUT') ?: 15),
            'local_domain' => env('MAIL_EHLO_DOMAIN', parse_url((string) env('APP_URL', 'http://localhost'), PHP_URL_HOST)),
        ],

        'ses' => [
            'transport' => 'ses',
        ],

        'postmark' => [
            'transport' => 'postmark',
            // 'message_stream_id' => env('POSTMARK_MESSAGE_STREAM_ID'),
            // 'client' => [
            //     'timeout' => 5,
            // ],
        ],

        'resend' => [
            'transport' => 'resend',
        ],

        'sendmail' => [
            'transport' => 'sendmail',
            'path' => env('MAIL_SENDMAIL_PATH', '/usr/sbin/sendmail -bs -i'),
        ],

        'log' => [
            'transport' => 'log',
            'channel' => env('MAIL_LOG_CHANNEL'),
        ],

        'array' => [
            'transport' => 'array',
        ],

        'failover' => [
            'transport' => 'failover',
            'mailers' => [
                'smtp',
                'log',
            ],
            'retry_after' => 60,
        ],

        'roundrobin' => [
            'transport' => 'roundrobin',
            'mailers' => [
                'ses',
                'postmark',
            ],
            'retry_after' => 60,
        ],

    ],

    /*
    |--------------------------------------------------------------------------
    | Global "From" Address
    |--------------------------------------------------------------------------
    |
    | You may wish for all emails sent by your application to be sent from
    | the same address. Here you may specify a name and address that is
    | used globally for all emails that are sent by your application.
    |
    */

    'from' => [
        'address' => env('MAIL_FROM_ADDRESS', 'hello@example.com'),
        'name' => env('MAIL_FROM_NAME', 'Iterpipe'),
    ],

    /*
    |--------------------------------------------------------------------------
    | Global Send Budget (FEAT-184)
    |--------------------------------------------------------------------------
    |
    | Maximum mails the main sender sends per UTC day, hour and calendar month,
    | set below the relay's quota. Security mail is always sent, task mail stops at 80 % of a
    | budget and the rest at 100 %. 0 (or empty) means no budget for that window.
    |
    */

    'budget' => [
        'daily' => (int) (env('MAIL_DAILY_BUDGET') ?: 0),
        'hourly' => (int) (env('MAIL_HOURLY_BUDGET') ?: 0),
        'monthly' => (int) (env('MAIL_MONTHLY_BUDGET') ?: 0),
    ],

    /*
    |--------------------------------------------------------------------------
    | Second Sender (FEAT-243)
    |--------------------------------------------------------------------------
    |
    | An optional second sending service for quote emails and Send email to a
    | contact only, with its own From address and its own daily, hourly and
    | monthly budgets. Everything else (sign-in and security mail, alerts,
    | invitations, invoices, task mail) stays on the default mailer and the
    | "budget" above, so contact mail can never use up the quota of password
    | resets. "mailer" is "secondary" (the SMTP mailer above) or an API mailer
    | other than the default one; empty means one sender and one budget, and the
    | values below are then ignored. Never point either at a "failover" or
    | "roundrobin" mailer: that would mix the two budgets and let one sender's
    | mail leave through the other. 0 (or empty) means no budget for that window.
    |
    */

    'secondary' => [
        'mailer' => env('MAIL_SECONDARY_MAILER') ?: null,
        'from_address' => env('MAIL_SECONDARY_FROM_ADDRESS') ?: null,
        'budget' => [
            'daily' => (int) (env('MAIL_SECONDARY_DAILY_BUDGET') ?: 0),
            'hourly' => (int) (env('MAIL_SECONDARY_HOURLY_BUDGET') ?: 0),
            'monthly' => (int) (env('MAIL_SECONDARY_MONTHLY_BUDGET') ?: 0),
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | "About Us" Footer (FEAT-244)
    |--------------------------------------------------------------------------
    |
    | Who runs the mail service and where to report abuse, added at the end of
    | every mail carried by the main sender (the second sender's mail never has
    | it), in HTML and in plain text. A value that is not set prints no line,
    | and with none set the mail is unchanged. Every recipient reads these
    | values, so they are public.
    |
    */

    'footer' => [
        'name' => env('MAIL_FOOTER_NAME') ?: null,
        'address' => env('MAIL_FOOTER_ADDRESS') ?: null,
        'phone' => env('MAIL_FOOTER_PHONE') ?: null,
        'email' => env('MAIL_FOOTER_EMAIL') ?: null,
        'abuse_name' => env('MAIL_FOOTER_ABUSE_NAME') ?: null,
        'abuse_contact' => env('MAIL_FOOTER_ABUSE_CONTACT') ?: null,
    ],

];
