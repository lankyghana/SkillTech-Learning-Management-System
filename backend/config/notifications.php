<?php

return [

    'mail' => [
        // Also email each notification to its recipient. Off by default: it needs a working
        // mailer and a queue worker. The in-app notification is stored either way.
        'enabled' => (bool) env('NOTIFICATIONS_MAIL_ENABLED', false),
    ],

];
