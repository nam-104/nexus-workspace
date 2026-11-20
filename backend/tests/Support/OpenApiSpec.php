<?php

namespace Tests\Support;

use Illuminate\Support\Facades\Artisan;
use LogicException;
use Symfony\Component\Yaml\Yaml;

/**
 * The OpenAPI document of the API, generated from the code by Scribe (php artisan scribe:generate), read for the
 * contract tests. It is generated once per test run.
 */
final class OpenApiSpec
{
    /** @var array<string, mixed>|null */
    private static ?array $spec = null;

    /**
     * @return array<string, mixed>
     */
    public static function load(): array
    {
        if (self::$spec !== null) {
            return self::$spec;
        }

        $exit = Artisan::call('scribe:generate', ['--no-interaction' => true]);

        if ($exit !== 0) {
            throw new LogicException('scribe:generate failed: '.Artisan::output());
        }

        $parsed = Yaml::parseFile(public_path('docs/openapi.yaml'));

        if (! is_array($parsed)) {
            throw new LogicException('The OpenAPI document is empty.');
        }

        return self::$spec = $parsed;
    }

    /**
     * Every documented operation as "METHOD /path".
     *
     * @return list<string>
     */
    public static function operations(): array
    {
        $operations = [];

        foreach ((array) (self::load()['paths'] ?? []) as $path => $methods) {
            // A path item also holds keys that are not operations (parameters shared by its operations, ...).
            foreach (array_intersect(array_keys((array) $methods), ['get', 'put', 'post', 'delete', 'patch', 'head', 'options']) as $method) {
                $operations[] = strtoupper($method).' '.$path;
            }
        }

        sort($operations);

        return $operations;
    }

    /**
     * The documented operation, or null.
     *
     * @return array<string, mixed>|null
     */
    public static function operation(string $method, string $path): ?array
    {
        $operation = self::load()['paths'][$path][strtolower($method)] ?? null;

        return is_array($operation) ? $operation : null;
    }

    /**
     * The documented status codes of an operation.
     *
     * @return list<int>
     */
    public static function statuses(string $method, string $path): array
    {
        $statuses = array_map('intval', array_keys((array) (self::operation($method, $path)['responses'] ?? [])));
        sort($statuses);

        return $statuses;
    }

    /**
     * The shapes of the documented JSON body of a response: the keys, nested, with "v" for any plain value and "[]"
     * for any list. Several when the status has several examples (Scribe writes them as a oneOf); empty when the
     * response is documented without a body.
     *
     * @return list<array<string, mixed>|string>
     */
    public static function bodyShapes(string $method, string $path, int $status): array
    {
        $schema = self::operation($method, $path)['responses'][$status]['content']['application/json']['schema'] ?? null;

        if (! is_array($schema)) {
            return [];
        }

        return array_values(array_map(fn (mixed $one) => self::shapeOfSchema((array) $one), (array) ($schema['oneOf'] ?? [$schema])));
    }

    /**
     * The field names of the `data` of a documented answer (of one item when `data` is a list), from the first documented
     * example of that status.
     *
     * @return list<string>
     */
    public static function dataFields(string $method, string $path, int $status): array
    {
        $schema = self::operation($method, $path)['responses'][$status]['content']['application/json']['schema'] ?? [];
        $schema = (array) (($schema['oneOf'] ?? [$schema])[0] ?? []);
        $data = (array) ($schema['properties']['data'] ?? []);
        $item = ($data['type'] ?? null) === 'array' ? (array) ($data['items'] ?? []) : $data;
        $fields = array_map('strval', array_keys((array) ($item['properties'] ?? [])));
        sort($fields);

        return $fields;
    }

    /**
     * The same notion of shape for a decoded JSON value.
     *
     * @return array<string, mixed>|string
     */
    public static function shapeOfValue(mixed $value): array|string
    {
        if (! is_array($value)) {
            return 'v';
        }

        if (array_is_list($value)) {
            return '[]';
        }

        $shape = [];

        foreach ($value as $key => $item) {
            $shape[(string) $key] = self::shapeOfValue($item);
        }

        ksort($shape);

        return $shape;
    }

    /**
     * The documented shape without the guarded fields that the response left out (GuardedResource drops a sensitive
     * field the caller may not see), at any depth. A guarded field that is there must still be documented.
     *
     * @param  array<string, mixed>|string  $documented
     * @param  array<string, mixed>|string  $actual
     * @param  list<string>  $guarded
     * @return array<string, mixed>|string
     */
    public static function withoutHidden(array|string $documented, array|string $actual, array $guarded): array|string
    {
        if (! is_array($documented) || ! is_array($actual)) {
            return $documented;
        }

        foreach ($documented as $key => $shape) {
            if (! array_key_exists($key, $actual)) {
                if (in_array($key, $guarded, true)) {
                    unset($documented[$key]);
                }
            } else {
                $documented[$key] = self::withoutHidden($shape, $actual[$key], $guarded);
            }
        }

        return $documented;
    }

    /**
     * @param  array<string, mixed>  $schema
     * @return array<string, mixed>|string
     */
    private static function shapeOfSchema(array $schema): array|string
    {
        $type = $schema['type'] ?? 'object';

        if ($type === 'array') {
            return '[]';
        }

        if ($type !== 'object') {
            return 'v';
        }

        $shape = [];

        foreach ((array) ($schema['properties'] ?? []) as $name => $property) {
            $shape[(string) $name] = self::shapeOfSchema((array) $property);
        }

        ksort($shape);

        return $shape;
    }
}
