<?php

namespace App\Shared\Security\Encryption;

use Illuminate\Contracts\Database\Eloquent\CastsAttributes;
use Illuminate\Database\Eloquent\Model;

/**
 * Keeps a column encrypted at rest: `EncryptedAttribute::class.':employees.salary,json'`. The first argument is the
 * purpose bound into the ciphertext (table.column); the second is "string" (default) or "json" for an array. null and
 * an empty string are stored as NULL.
 *
 * @implements CastsAttributes<mixed, mixed>
 */
final class EncryptedAttribute implements CastsAttributes
{
    public function __construct(private readonly string $purpose, private readonly string $format = 'string') {}

    public function get(Model $model, string $key, mixed $value, array $attributes): mixed
    {
        if ($value === null) {
            return null;
        }

        $plain = app(DataKeyring::class)->decrypt((string) $value, $this->purpose);

        return $this->format === 'json' ? json_decode($plain, true, 512, JSON_THROW_ON_ERROR) : $plain;
    }

    public function set(Model $model, string $key, mixed $value, array $attributes): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        $plain = $this->format === 'json' ? json_encode($value, JSON_THROW_ON_ERROR) : (string) $value;

        return app(DataKeyring::class)->encrypt($plain, $this->purpose);
    }
}
