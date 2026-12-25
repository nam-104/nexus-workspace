<?php

namespace App\Modules\Work\Infrastructure\Services;

use App\Shared\Infrastructure\Cache\TenantCache;
use App\Shared\Security\Sanitization\SafeMarkdown;

/**
 * The HTML of comments. Making it takes milliseconds for a long text, and much more for one written to be slow, so it is
 * kept in the cache of the tenant under a key made of the rules' version and the text itself: another text or other rules
 * are another entry, and nothing has to be deleted.
 *
 * Whoever adds something that changes without the text (the name of a person mentioned) puts it in after the cache.
 */
final class CommentHtml
{
    /** Seconds an entry lives: one day. */
    public const TTL = 86400;

    /** Texts made into HTML before they are kept, so a request that runs out of time leaves less to the next one. */
    private const BATCH = 10;

    public function __construct(
        private readonly TenantCache $cache,
        private readonly SafeMarkdown $markdown,
    ) {}

    /**
     * @param  array<string, string>  $bodies
     * @return array<string, string> the HTML of each, under the same key
     */
    public function of(array $bodies): array
    {
        $keys = array_map(self::key(...), $bodies);
        $known = array_filter($this->cache->many(array_values(array_unique($keys))), is_string(...));

        $missing = [];
        foreach ($keys as $name => $key) {
            if (! isset($known[$key])) {
                $missing[$key] = $bodies[$name];
            }
        }
        foreach (array_chunk($missing, self::BATCH, preserve_keys: true) as $batch) {
            $made = array_map($this->markdown->toHtml(...), $batch);
            $this->cache->putMany($made, self::TTL);
            $known += $made;
        }

        return array_map(fn (string $key): string => $known[$key], $keys);
    }

    public static function key(string $body): string
    {
        return 'comment_html:v'.SafeMarkdown::VERSION.':'.hash('sha256', $body);
    }
}
