<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Invitations to a workspace (P2-05)
    |--------------------------------------------------------------------------
    |
    | expire_days: how long an invitation can be accepted, counted from the moment it is sent (or sent again).
    | max_open: how many invitations a workspace may have open at once. Only those that can still be accepted count: one
    | that has expired holds no place, so a workspace that let some lapse can always invite again.
    | public_per_ip, public_decay_seconds: how many times one address may ask about or accept an invitation (the two routes that
    | need no sign-in) in the window.
    | send_per_minute: how many invitations, or invitations sent again, one person may send from one workspace in a minute.
    | resend_per_invitation, resend_decay_minutes: how many times one invitation may be sent again in the window (sending
    | again does not raise the number of open invitations, so the limit of open ones does not stop it).
    |
    */

    'expire_days' => max(1, (int) env('INVITATION_EXPIRE_DAYS', 7)),

    'max_open' => max(1, (int) env('INVITATION_MAX_OPEN', 100)),

    'public_per_ip' => max(1, (int) env('INVITATION_PUBLIC_PER_IP', 30)),

    'public_decay_seconds' => max(1, (int) env('INVITATION_PUBLIC_DECAY', 60)),

    'send_per_minute' => max(1, (int) env('INVITATION_SEND_PER_MINUTE', 20)),

    'resend_per_invitation' => max(1, (int) env('INVITATION_RESEND_PER_INVITATION', 3)),

    'resend_decay_minutes' => max(1, (int) env('INVITATION_RESEND_DECAY_MINUTES', 60)),

];
