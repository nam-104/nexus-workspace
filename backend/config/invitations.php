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
    |
    */

    'expire_days' => max(1, (int) env('INVITATION_EXPIRE_DAYS', 7)),

    'max_open' => max(1, (int) env('INVITATION_MAX_OPEN', 100)),

];
