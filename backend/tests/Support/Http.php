<?php

namespace Tests\Support;

use App\Modules\Identity\Infrastructure\Persistence\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Testing\TestResponse;
use LogicException;
use Pest\TestSuite;
use Symfony\Component\HttpFoundation\Response;
use Tests\TestCase;

/**
 * One HTTP request at a time against the application, the way a browser or client sends it. Headers, cookies and the
 * signed-in user are set for that request only, so nothing from an earlier request in the same test leaks into it.
 */
final class Http
{
    /**
     * @param  array<string, string>  $headers
     * @param  array<string, mixed>  $body
     * @param  array<string, string>  $cookies  raw cookie values, exactly as the server sent them (already encrypted)
     * @param  array<string, string>  $server  server variables, for example REMOTE_ADDR
     * @return TestResponse<Response>
     */
    public static function send(string $method, string $uri, array $headers = [], array $body = [], array $cookies = [], ?User $actingAs = null, array $server = []): TestResponse
    {
        $test = self::test();
        $test->flushHeaders();
        app('auth')->forgetGuards();
        // The authentication middleware makes its guard the default one, and in a test that outlives the request: start
        // every request from the configured default, as a new process would.
        app('auth')->shouldUse('web');
        self::forgetSessionOfPreviousRequest();

        if ($actingAs !== null) {
            $test->actingAs($actingAs);
        }

        // JSON requests only carry cookies when credentials are on, like a browser fetch with credentials.
        return $test->withCredentials()->withUnencryptedCookies($cookies)->withServerVariables($server)->withHeaders($headers)->json($method, $uri, $body);
    }

    /**
     * A multipart request that sends one file, as a browser form does. Set up like send(): nothing from an earlier request
     * in the same test leaks into it.
     *
     * @param  array<string, string>  $headers
     * @param  array<string, mixed>  $fields  the fields of the form besides the file
     * @return TestResponse<Response>
     */
    public static function upload(string $uri, array $headers, array $fields, string $content, string $filename = 'employees.csv', string $field = 'file'): TestResponse
    {
        $test = self::test();
        $test->flushHeaders();
        app('auth')->forgetGuards();
        app('auth')->shouldUse('web');
        self::forgetSessionOfPreviousRequest();

        $file = UploadedFile::fake()->createWithContent($filename, $content);

        return $test->withCredentials()->withHeaders($headers + ['Accept' => 'application/json'])->post($uri, $fields + [$field => $file]);
    }

    /**
     * A plain request that does not announce JSON (no Accept header), as a careless API client sends it.
     *
     * @param  array<string, string>  $server  server variables, for example HTTP_AUTHORIZATION
     * @return TestResponse<Response>
     */
    public static function sendWithoutAccept(string $method, string $uri, array $server = []): TestResponse
    {
        $test = self::test();
        $test->flushHeaders();
        app('auth')->forgetGuards();
        app('auth')->shouldUse('web');
        self::forgetSessionOfPreviousRequest();

        return $test->call($method, $uri, [], [], [], $server);
    }

    /**
     * A preflight request, as a browser sends it before a cross-origin call.
     *
     * @return TestResponse<Response>
     */
    public static function preflight(string $uri, string $origin, string $method = 'POST', string $requestHeaders = 'content-type,x-tenant-id'): TestResponse
    {
        $test = self::test();
        $test->flushHeaders();

        return $test->call('OPTIONS', $uri, [], [], [], [
            'HTTP_ORIGIN' => $origin,
            'HTTP_ACCESS_CONTROL_REQUEST_METHOD' => $method,
            'HTTP_ACCESS_CONTROL_REQUEST_HEADERS' => $requestHeaders,
        ]);
    }

    /**
     * The cookies a response sets, name => raw value (what a browser would store and send back).
     *
     * @param  TestResponse<Response>  $response
     * @return array<string, string>
     */
    public static function cookiesOf(TestResponse $response): array
    {
        $cookies = [];

        foreach ($response->baseResponse->headers->getCookies() as $cookie) {
            $cookies[$cookie->getName()] = (string) $cookie->getValue();
        }

        return $cookies;
    }

    private static function test(): TestCase
    {
        $test = TestSuite::getInstance()->test;

        if (! $test instanceof TestCase) {
            throw new LogicException('No Laravel test case is running.');
        }

        return $test;
    }

    /**
     * The test application lives for the whole test and its session store is one object: without this, values a
     * request left in it would still be there for the next request, which a real server never does. The stored
     * sessions themselves (the handler) are kept, so a cookie still finds its session.
     */
    private static function forgetSessionOfPreviousRequest(): void
    {
        if (app()->resolved('session.store')) {
            app('session.store')->flush();
        }
    }
}
