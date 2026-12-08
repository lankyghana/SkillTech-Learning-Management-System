<?php

return [

    'mail' => [
        // Also email each notification to its recipient. Off by default: it needs a working
        // mailer and a queue worker. The in-app notification is stored either way.
        'enabled' => (bool) env('NOTIFICATIONS_MAIL_ENABLED', false),
    ],

    // When students are told about payments (#49). Each message is sent once.
    'payment_reminders' => [
        // Days before an installment due date, and before the payment deadline.
        'days_before' => [7, 1],

        // Days after the first overdue notice, which is sent once the grace period has passed.
        // Nothing more is sent after the last of these.
        'overdue_follow_up_days' => [7, 14],
    ],

];
