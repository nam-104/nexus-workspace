<?php

namespace Tests\Support;

use App\Modules\Identity\Infrastructure\Persistence\Models\User;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;

/**
 * The browser side of the cookie session: the headers a stateful origin sends, the cookie jar, and the CSRF token.
 */
final class AuthFlow
{
    public const ORIGIN = 'http://localhost:5173';

    /**
     * The cookies the browser holds (raw values as the server sent them).
     *
     * @var array<string, string>
     */
    public static array $jar = [];

    public static function reset(): void
    {
        self::$jar = [];
    }

    /**
     * Makes the CSRF middleware really check tokens: Laravel skips the check when the environment is "testing".
     */
    public static function enforceCsrf(): void
    {
        app()->instance('env', 'local');
    }

    /**
     * @param  array<string, string>  $extra
     * @return array<string, string>
     */
    public static function headers(array $extra = []): array
    {
        return ['Origin' => self::ORIGIN, 'Referer' => self::ORIGIN.'/', ...$extra];
    }

    /**
     * GET /sanctum/csrf-cookie as the SPA does before it signs in; keeps the cookies.
     *
     * @return TestResponse<Response>
     */
    public static function csrfCookie(): TestResponse
    {
        $response = Http::send('GET', '/sanctum/csrf-cookie', self::headers(), cookies: self::$jar);
        self::remember($response);

        return $response;
    }

    /**
     * A request with the cookies and, for a state-changing method, the CSRF header.
     *
     * @param  array<string, mixed>  $body
     * @param  array<string, string>  $headers
     * @param  array<string, string>  $server
     * @return TestResponse<Response>
     */
    public static function send(string $method, string $uri, array $body = [], array $headers = [], bool $withCsrf = true, array $server = []): TestResponse
    {
        $extra = $headers;

        if ($withCsrf && isset(self::$jar['XSRF-TOKEN'])) {
            $extra['X-XSRF-TOKEN'] = urldecode(self::$jar['XSRF-TOKEN']);
        }

        $response = Http::send($method, $uri, self::headers($extra), $body, self::$jar, server: $server);
        self::remember($response);

        return $response;
    }

    /**
     * Signs in the way the SPA does: CSRF cookie first, then the credentials.
     *
     * @param  array<string, string>  $server
     * @return TestResponse<Response>
     */
    public static function login(User|string $email, string $password = 'password', array $server = []): TestResponse
    {
        if (self::$jar === []) {
            self::csrfCookie();
        }

        return self::send('POST', '/api/v1/auth/login', ['email' => $email instanceof User ? $email->email : $email, 'password' => $password], server: $server);
    }

    /**
     * Name of the session cookie, and its raw value in the jar.
     */
    public static function sessionCookieName(): string
    {
        return (string) config('session.cookie');
    }

    public static function sessionCookie(): ?string
    {
        return self::$jar[self::sessionCookieName()] ?? null;
    }

    /**
     * The id of the session the browser holds (the cookie holds it encrypted).
     */
    public static function sessionId(): string
    {
        $value = Crypt::decryptString(urldecode((string) self::sessionCookie()));

        return explode('|', $value, 2)[1];
    }

    /**
     * @param  TestResponse<Response>  $response
     */
    private static function remember(TestResponse $response): void
    {
        foreach ($response->baseResponse->headers->getCookies() as $cookie) {
            if ($cookie->isCleared()) {
                unset(self::$jar[$cookie->getName()]);

                continue;
            }

            self::$jar[$cookie->getName()] = (string) $cookie->getValue();
        }
    }
}
