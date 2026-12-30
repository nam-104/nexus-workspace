<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Notifications (P3-10)
    |--------------------------------------------------------------------------
    |
    | email_after_minutes: how long the first notification waits for others before one email is sent of them all. What is
    | read in the app meanwhile is left out. The wait is that of the queue: the "sync" queue has none, so no email is sent
    | with it unless this is 0.
    | timezone: whose calendar says what is due tomorrow, for every workspace.
    |
    */

    'email_after_minutes' => max(0, (int) env('NOTIFICATION_EMAIL_AFTER_MINUTES', 10)),

    'timezone' => (string) env('NOTIFICATION_TIMEZONE', 'Asia/Ho_Chi_Minh'),

];
