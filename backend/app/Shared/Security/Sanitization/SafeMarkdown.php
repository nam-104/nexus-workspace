<?php

namespace App\Shared\Security\Sanitization;

use League\CommonMark\Environment\Environment;
use League\CommonMark\Extension\Autolink\AutolinkExtension;
use League\CommonMark\MarkdownConverter;
use Symfony\Component\HtmlSanitizer\HtmlSanitizer;
use Symfony\Component\HtmlSanitizer\HtmlSanitizerConfig;

/**
 * The text of a person (Markdown) as HTML that is safe to show, made when it is read: only the text is stored. The one
 * place of the application that makes HTML of typed text. Two libraries, one behind the other: CommonMark writes the
 * elements of MarkdownSyntax and escapes every tag that was typed; the sanitizer lets through only what is listed here,
 * whatever the first one let out.
 */
final class SafeMarkdown
{
    /** Raise it with every change of what comes out for the same text: HTML kept in a cache under it is then made anew. */
    public const VERSION = 1;

    private readonly MarkdownConverter $markdown;

    private readonly HtmlSanitizer $sanitizer;

    public function __construct()
    {
        $environment = new Environment([
            'html_input' => 'escape',
            'allow_unsafe_links' => false,
            // A list in a quote in a list: what is deeper stays text, so a crafted text cannot use up memory and time.
            'max_nesting_level' => 20,
            'max_delimiters_per_line' => 1000,
            // Enter is a new line, as in the box the text was typed in.
            'renderer' => ['soft_break' => "<br>\n"],
            'autolink' => ['allowed_protocols' => ['https', 'http'], 'default_protocol' => 'https'],
        ]);
        $environment->addExtension(new MarkdownSyntax)->addExtension(new AutolinkExtension);

        $this->markdown = new MarkdownConverter($environment);
        $this->sanitizer = new HtmlSanitizer((new HtmlSanitizerConfig)
            ->allowElement('p')
            ->allowElement('br')
            ->allowElement('strong')
            ->allowElement('em')
            ->allowElement('del')
            ->allowElement('code')
            ->allowElement('pre')
            ->allowElement('blockquote')
            ->allowElement('ul')
            ->allowElement('ol')
            ->allowElement('li', ['value'])
            ->allowElement('a', ['href'])
            ->allowLinkSchemes(['http', 'https', 'mailto'])
            ->forceAttribute('a', 'rel', 'noopener noreferrer nofollow')
            ->forceAttribute('a', 'target', '_blank')
            // The default cuts the text after 20,000 bytes, less than a long comment in Vietnamese: who stores the text limits it.
            ->withMaxInputLength(-1));
    }

    public function toHtml(string $markdown): string
    {
        return $this->sanitizer->sanitize($this->markdown->convert($markdown)->getContent());
    }
}
