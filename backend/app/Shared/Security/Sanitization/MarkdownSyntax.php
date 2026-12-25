<?php

namespace App\Shared\Security\Sanitization;

use League\CommonMark\Environment\EnvironmentBuilderInterface;
use League\CommonMark\Event\DocumentParsedEvent;
use League\CommonMark\Event\DocumentPreParsedEvent;
use League\CommonMark\Extension\CommonMark\CommonMarkCoreExtension;
use League\CommonMark\Extension\CommonMark\Delimiter\Processor\EmphasisDelimiterProcessor;
use League\CommonMark\Extension\CommonMark\Node\Block\BlockQuote;
use League\CommonMark\Extension\CommonMark\Node\Block\FencedCode;
use League\CommonMark\Extension\CommonMark\Node\Block\ListBlock;
use League\CommonMark\Extension\CommonMark\Node\Block\ListItem;
use League\CommonMark\Extension\CommonMark\Node\Inline\Code;
use League\CommonMark\Extension\CommonMark\Node\Inline\Emphasis;
use League\CommonMark\Extension\CommonMark\Node\Inline\Link;
use League\CommonMark\Extension\CommonMark\Node\Inline\Strong;
use League\CommonMark\Extension\CommonMark\Parser\Block\BlockQuoteStartParser;
use League\CommonMark\Extension\CommonMark\Parser\Block\FencedCodeStartParser;
use League\CommonMark\Extension\CommonMark\Parser\Block\ListBlockStartParser;
use League\CommonMark\Extension\CommonMark\Parser\Inline\AutolinkParser;
use League\CommonMark\Extension\CommonMark\Parser\Inline\BacktickParser;
use League\CommonMark\Extension\CommonMark\Parser\Inline\CloseBracketParser;
use League\CommonMark\Extension\CommonMark\Parser\Inline\EscapableParser;
use League\CommonMark\Extension\CommonMark\Parser\Inline\OpenBracketParser;
use League\CommonMark\Extension\CommonMark\Renderer\Block\BlockQuoteRenderer;
use League\CommonMark\Extension\CommonMark\Renderer\Block\FencedCodeRenderer;
use League\CommonMark\Extension\CommonMark\Renderer\Block\ListBlockRenderer;
use League\CommonMark\Extension\CommonMark\Renderer\Block\ListItemRenderer;
use League\CommonMark\Extension\CommonMark\Renderer\Inline\CodeRenderer;
use League\CommonMark\Extension\CommonMark\Renderer\Inline\EmphasisRenderer;
use League\CommonMark\Extension\CommonMark\Renderer\Inline\LinkRenderer;
use League\CommonMark\Extension\CommonMark\Renderer\Inline\StrongRenderer;
use League\CommonMark\Extension\ConfigurableExtensionInterface;
use League\CommonMark\Extension\Strikethrough\StrikethroughExtension;
use League\CommonMark\Input\MarkdownInput;
use League\CommonMark\Node\Block\Document;
use League\CommonMark\Node\Block\Paragraph;
use League\CommonMark\Node\Inline\Newline;
use League\CommonMark\Node\Inline\Text;
use League\CommonMark\Node\StringContainerInterface;
use League\CommonMark\Parser\Inline\NewlineParser;
use League\CommonMark\Renderer\Block\DocumentRenderer;
use League\CommonMark\Renderer\Block\ParagraphRenderer;
use League\CommonMark\Renderer\Inline\NewlineRenderer;
use League\CommonMark\Renderer\Inline\TextRenderer;
use League\Config\ConfigurationBuilderInterface;
use Normalizer;
use RuntimeException;

/**
 * The part of Markdown that people can use: bold, italic, struck through, code, links, lists and quotes. What is not
 * registered here is not syntax and stays text: tags, pictures, headings, lines, code by indenting, references.
 *
 * Most people do not know they write Markdown. Where everyday text would lose characters (20*30*40, >10 people), it is
 * shown as it was typed (see AS_TYPED).
 */
final class MarkdownSyntax implements ConfigurableExtensionInterface
{
    /**
     * The characters that are no syntax in the places of AS_TYPED, each with the one that stands in for it while the text is
     * parsed. Unicode keeps U+FDD0 to U+FDEF for use inside a program, so no text has them.
     */
    private const STAND_INS = [
        '*' => "\u{FDD0}",
        '_' => "\u{FDD1}",
        '~' => "\u{FDD2}",
        '<' => "\u{FDD3}",
        '>' => "\u{FDD4}",
        ':' => "\u{FDD5}",
        '(' => "\u{FDD6}",
        '\\' => "\u{FDD7}",
        '-' => "\u{FDD8}",
        '@' => "\u{FDD9}",
    ];

    private const AS_TYPED = <<<'REGEX'
        {
            \]\(\s*+<?(?:https?://|mailto:)\S++(*SKIP)(*FAIL)           # an address is left whole
          | <(?:https?://|mailto:)\S++(*SKIP)(*FAIL)
          | (?:https?://|www\.|mailto:)(?:(?!@\{[0-9a-f-]{36}\})\S)++(*SKIP)(*FAIL)
          | (?<![\w.+-])[\w.+-]++@(*SKIP)(*FAIL)                        # so is that of a mail
          | @(?=\{[0-9a-f-]{36}\})                                      # but it ends where a person is mentioned (Mentions)
          | (?<![^\s"'(\[:=])(?:[a-z]:\\|\\\\(?=[\pL\pN])|\.\.?\\|%\w++%\\)
            (?:[^\\/:*?"<>|@\r\n]*+\\)*+\S*+                            # D:\_Old\(2026), \\server\New files\_a
          | (?<=[\pL\pM\pN)\]%])\*++(?=[\pL\pN(\[])                     # 20*30*40, (a+b)*c*(d+e)
          | (?<=[/(\[])(?:\*++|_++)(?=[)\].,;/])                        # (*) a note, /var/*.log, [__] yes
          | (?<![^\s(\[:=])(?:[*_]++[^\pL\pN\s*_\\`()<>"'\[\]]++)+[*_]++   # __/__/2026, ***-***-123, *.*
          | (?<!\S)(?:\*_|_\*)[*_]*+(?![^\s,.;!?)])                     # *_*
          | ^[ \t]*+([-*])(?:[ \t]++\g{-1}){2,}+[ \t\r]*+$              # - - -
          | (?<=[\pL\pM\pN])\~++(?=[\pL\pN]) | (?<!\~)\~(?!\~)          # 5~7 days or 8~10 days, ~5 days or ~6 days
          | \*{4,}+ | _{3,}+ | \~{3,}+                                  # pin:****, Name:____, ~~~ a title ~~~
          | >++(?=\S)                                                   # >10 people
          | <(?!https?://|mailto:)                                      # Nam <nam@example.com>
          | (?<=\]):                                                    # [Note]: done
          | (?<=\])\((?!\s*+<?(?:https?://[^\s/()<>]|mailto:))          # [Urgent](Friday)
        }xmiu
        REGEX;

    public function configureSchema(ConfigurationBuilderInterface $builder): void
    {
        (new CommonMarkCoreExtension)->configureSchema($builder);
    }

    public function register(EnvironmentBuilderInterface $environment): void
    {
        // The priorities are those of CommonMarkCoreExtension.
        $environment
            ->addBlockStartParser(new BlockQuoteStartParser, 70)
            ->addBlockStartParser(new FencedCodeStartParser, 50)
            ->addBlockStartParser(new ListBlockStartParser, 10)
            ->addInlineParser(new NewlineParser, 200)
            ->addInlineParser(new BacktickParser, 150)
            ->addInlineParser(new EscapableParser, 80)
            ->addInlineParser(new AutolinkParser, 50)
            ->addInlineParser(new CloseBracketParser, 30)
            ->addInlineParser(new OpenBracketParser, 20)
            ->addDelimiterProcessor(new EmphasisDelimiterProcessor('*'))
            ->addDelimiterProcessor(new EmphasisDelimiterProcessor('_'))
            ->addRenderer(Document::class, new DocumentRenderer)
            ->addRenderer(Paragraph::class, new ParagraphRenderer)
            ->addRenderer(BlockQuote::class, new BlockQuoteRenderer)
            ->addRenderer(FencedCode::class, new FencedCodeRenderer)
            ->addRenderer(ListBlock::class, new ListBlockRenderer)
            ->addRenderer(ListItem::class, new ListItemRenderer)
            ->addRenderer(Text::class, new TextRenderer)
            ->addRenderer(Newline::class, new NewlineRenderer)
            ->addRenderer(Code::class, new CodeRenderer)
            ->addRenderer(Emphasis::class, new EmphasisRenderer)
            ->addRenderer(Strong::class, new StrongRenderer)
            ->addRenderer(Link::class, new LinkRenderer)
            ->addEventListener(DocumentPreParsedEvent::class, $this->standIn(...))
            ->addEventListener(DocumentParsedEvent::class, $this->putBack(...));

        (new StrikethroughExtension)->register($environment);
    }

    private function standIn(DocumentPreParsedEvent $event): void
    {
        // Letters and their marks in one character: the address of a link ends at a mark that stands alone.
        $typed = str_replace(self::STAND_INS, '', (string) Normalizer::normalize($event->getMarkdown()->getContent()));
        $text = preg_replace_callback(self::AS_TYPED, fn (array $match): string => strtr($match[0], self::STAND_INS), $typed);

        $event->replaceMarkdown(new MarkdownInput($text ?? throw new RuntimeException(preg_last_error_msg())));
    }

    /**
     * The typed characters again, and what the HTML would otherwise leave out: the words behind the marks of a block of code
     * (a single word is the name of a language), and the number in front of an item (2. 5. 9. would become 2. 3. 4.). The
     * same number in front of every item is the usual way to let the page count.
     */
    private function putBack(DocumentParsedEvent $event): void
    {
        $typed = array_flip(self::STAND_INS);

        foreach ($event->getDocument()->iterator() as $node) {
            if ($node instanceof FencedCode && preg_match('/^[\w.+#-]*$/D', $node->getInfo() ?? '') !== 1) {
                $node->setLiteral($node->getInfo()."\n".$node->getLiteral());
            }

            if ($node instanceof StringContainerInterface) {
                $node->setLiteral(strtr($node->getLiteral(), $typed));
            } elseif ($node instanceof ListItem && $node->getListData()->type === ListBlock::TYPE_ORDERED) {
                $before = $node->previous();
                if (! $before instanceof ListItem || $before->getListData()->start !== $node->getListData()->start) {
                    $node->data->set('attributes/value', (string) $node->getListData()->start);
                }
            }
        }
    }
}
