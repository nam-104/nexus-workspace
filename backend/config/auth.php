<?php

use App\Modules\Identity\Infrastructure\Persistence\Models\User;

return [

    /*
    |--------------------------------------------------------------------------
    | Authentication Defaults
    |--------------------------------------------------------------------------
    |
    | This option defines the default authentication "guard" and password
    | reset "broker" for your application. You may change these values
    | as required, but they're a perfect start for most applications.
    |
    */

    'defaults' => [
        'guard' => env('AUTH_GUARD', 'web'),
        'passwords' => env('AUTH_PASSWORD_BROKER', 'users'),
    ],

    /*
    |--------------------------------------------------------------------------
    | Authentication Guards
    |--------------------------------------------------------------------------
    |
    | Next, you may define every authentication guard for your application.
    | Of course, a great default configuration has been defined for you
    | which utilizes session storage plus the Eloquent user provider.
    |
    | All authentication guards have a user provider, which defines how the
    | users are actually retrieved out of your database or other storage
    | system used by the application. Typically, Eloquent is utilized.
    |
    | Supported: "session"
    |
    */

    'guards' => [
        'web' => [
            'driver' => 'session',
            'provider' => 'users',
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | User Providers
    |--------------------------------------------------------------------------
    |
    | All authentication guards have a user provider, which defines how the
    | users are actually retrieved out of your database or other storage
    | system used by the application. Typically, Eloquent is utilized.
    |
    | If you have multiple user tables or models you may configure multiple
    | providers to represent the model / table. These providers may then
    | be assigned to any extra authentication guards you have defined.
    |
    | Supported: "database", "eloquent"
    |
    */

    'providers' => [
        'users' => [
            // Eloquent users, but only ACTIVE ones (App\Modules\Identity\Infrastructure\Services\ActiveEloquentUserProvider).
            'driver' => 'active-eloquent',
            'model' => env('AUTH_MODEL', User::class),
        ],

        // 'users' => [
        //     'driver' => 'database',
        //     'table' => 'users',
        // ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Resetting Passwords
    |--------------------------------------------------------------------------
    |
    | These configuration options specify the behavior of Laravel's password
    | reset functionality, including the table utilized for token storage
    | and the user provider that is invoked to actually retrieve users.
    |
    | The expiry time is the number of minutes that each reset token will be
    | considered valid. This security feature keeps tokens short-lived so
    | they have less time to be guessed. You may change this as needed.
    |
    | The throttle setting is the number of seconds a user must wait before
    | generating more password reset tokens. This prevents the user from
    | quickly generating a very large amount of password reset tokens.
    |
    */

    'passwords' => [
        'users' => [
            'provider' => 'users',
            'table' => env('AUTH_PASSWORD_RESET_TOKEN_TABLE', 'password_reset_tokens'),
            'expire' => 60,
            'throttle' => 60,
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Password Confirmation Timeout
    |--------------------------------------------------------------------------
    |
    | Here you may define the number of seconds before a password confirmation
    | window expires and users are asked to re-enter their password via the
    | confirmation screen. By default, the timeout lasts for three hours.
    |
    */

    'password_timeout' => env('AUTH_PASSWORD_TIMEOUT', 10800),

    /*
    |--------------------------------------------------------------------------
    | Login Throttling
    |--------------------------------------------------------------------------
    |
    | Failed sign-ins allowed per decay window: for one account from one address, and for one address in total.
    |
    */

    'login_throttle' => [
        'per_account_and_ip' => (int) env('LOGIN_THROTTLE_PER_ACCOUNT', 5),
        'per_ip' => (int) env('LOGIN_THROTTLE_PER_IP', 30),
        'decay_seconds' => (int) env('LOGIN_THROTTLE_DECAY', 60),
    ],

    /*
    |--------------------------------------------------------------------------
    | Bearer Token Throttling
    |--------------------------------------------------------------------------
    |
    | Refused Bearer tokens (401) allowed per decay window from one address; past it the address is answered 429 until the
    | window ends. Generous on purpose: a whole office may share one address. See ThrottleTokenGuessing.
    |
    */

    'token_throttle' => [
        'per_ip' => (int) env('TOKEN_THROTTLE_PER_IP', 60),
        'decay_seconds' => (int) env('TOKEN_THROTTLE_DECAY', 60),
    ],

    /*
    |--------------------------------------------------------------------------
    | Password Reset
    |--------------------------------------------------------------------------
    |
    | Lifetime of a reset token, and how often reset mails can be asked for and reset tokens tried (per decay window).
    |
    */

    'password_reset' => [
        'expire_minutes' => (int) env('PASSWORD_RESET_EXPIRE', 30),
        // The first owner of a new workspace may open the invitation the next day.
        'owner_invitation_hours' => (int) env('OWNER_INVITATION_HOURS', 72),
        'per_account_and_ip' => (int) env('PASSWORD_RESET_PER_ACCOUNT', 3),
        'per_ip' => (int) env('PASSWORD_RESET_PER_IP', 20),
        'decay_seconds' => (int) env('PASSWORD_RESET_DECAY', 3600),
    ],

];
