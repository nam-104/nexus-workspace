<?php

use Tests\Architecture\SourceScanner;

// Rules of docs/architecture/shared-foundation.md (Security/Sanitization): text of a person becomes HTML only through
// Shared\Security\Sanitization\SafeMarkdown, so there is one list of what may come out.

const SANITIZATION_HOME = 'app/Shared/Security/Sanitization/';

/**
 * @return list<string>
 */
function waysToHtml(string $source): array
{
    $ways = array_filter(SourceScanner::imports($source), fn (string $import): bool => preg_match('/^(?:League\\\\CommonMark|Symfony\\\\Component\\\\HtmlSanitizer|Illuminate\\\\Support\\\\HtmlString)\b/', $import) === 1);

    preg_match_all('/\bLeague\\\\CommonMark\\\\|\bSymfony\\\\Component\\\\HtmlSanitizer\\\\|\bHtmlString\b|\b(?:inlineM|m)arkdown\s*\(|\btoHtmlString\s*\(|\bstrip_tags\s*\(|\bstripTags\s*\(/', SourceScanner::code($source), $calls);

    return array_values(array_unique([...$ways, ...$calls[0]]));
}

it('makes HTML of typed text only in Shared\Security\Sanitization', function () {
    $violations = [];

    foreach (SourceScanner::files('app') as $path => $source) {
        if (! str_starts_with($path, SANITIZATION_HOME) && ($ways = waysToHtml($source)) !== []) {
            $violations[] = "$path makes HTML itself (use SafeMarkdown): ".implode(', ', $ways);
        }
    }

    expect($violations)->toBe([]);
});

it('knows the ways around it', function (string $code, bool $found) {
    expect(waysToHtml("<?php\n\n$code") !== [])->toBe($found);
})->with([
    'the converter of the library' => ['use League\CommonMark\GithubFlavoredMarkdownConverter;', true],
    'the converter by its full name' => ['$a = new \League\CommonMark\CommonMarkConverter;', true],
    'the sanitizer of the library' => ['use Symfony\Component\HtmlSanitizer\HtmlSanitizer;', true],
    'the helper of Laravel' => ['$a = Str::markdown($b);', true],
    'the fluent helper of Laravel' => ['$a = str($b)->inlineMarkdown();', true],
    'HTML that is not escaped' => ['use Illuminate\Support\HtmlString;', true],
    'tags cut out by hand' => ['$a = strip_tags($b);', true],
    'the one way' => ['use App\Shared\Security\Sanitization\SafeMarkdown; $a = $this->safeMarkdown->toHtml($b);', false],
    'a comment that names one' => ['// not Str::markdown()', false],
]);
