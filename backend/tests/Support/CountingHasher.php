<?php

namespace Tests\Support;

use Illuminate\Hashing\HashManager;

/**
 * The real hasher, counting how many password checks were made, so a test can show that an unknown e-mail still costs
 * a password check.
 */
final class CountingHasher extends HashManager
{
    public int $checks = 0;

    /**
     * @param  string  $value
     * @param  string  $hashedValue
     * @param  array<string, mixed>  $options
     */
    public function check($value, $hashedValue, array $options = []): bool
    {
        $this->checks++;

        return parent::check($value, $hashedValue, $options);
    }
}
