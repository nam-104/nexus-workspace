<?php

use App\Shared\Security\Sanitization\SafeMarkdown;
use Dom\HTMLDocument;
use League\CommonMark\Exception\UnexpectedEncodingException;
use Tests\Support\XssPayloads;

// Task P3-06, step 6.2: the Markdown of a person as HTML. A page shows this HTML as it is, so two things are proven here:
// nothing that is typed can run or change the page, and nothing that is typed is lost on the way.

// Every tag that may come out, letter by letter. It is checked on the text and not on a parsed page: a sanitizer is fooled
// by HTML that two parsers read in two ways, and a `<` that starts none of these tags leaves nothing to read in two ways.
const SAFE_HTML = '~^(?:[^<>]++|</?(?:p|strong|em|del|code|pre|blockquote|ul|ol|li)>|<br />|<li value="\d{1,9}">|</a>'
    .'|<a(?: href="(?:https?://|mailto:)[^"<>\s]++")? rel="noopener noreferrer nofollow" target="_blank">)*+$~D';

function safeHtml(string $markdown): string
{
    static $safeMarkdown = new SafeMarkdown;

    return $safeMarkdown->toHtml($markdown);
}

// The HTML is kept in caches under SafeMarkdown::VERSION (comments: CommentHtml). When this fails because the rules or a
// library changed what comes out, raise VERSION and write the new pair here, or old HTML stays on the page for a day.
it('raises its version when other HTML comes out for the same text', function () {
    $text = "**a** *b* ~~c~~ `d <e>` <script>f</script> [g](https://a.test/?h=1&i=2) [j](javascript:k) www.l.test m@n.test\no\n\n"
        ."> p\n> - q\n>   5. r\n\n```\n<s>\n```\n\n# t\n\n![u](https://a.test/v.png)\n\n20*30*40 D:\\_w \u{202E}x & y";

    // What CommonMark 2.12 reads differently from 2.11, so the next such change is noticed here.
    $text .= "\n\n_an@example.com_ [xem http://x.com/?q=1] foo**~~bar~~**baz\n\n```a `b``c` ``d``";

    expect([SafeMarkdown::VERSION, hash('sha256', safeHtml($text))])->toBe([2, 'ec7f05f1512ba302dca351eee62e3ca1f62ea22c9634ccdffa34d6d72398951f']);
})->group('sec');

function pageOf(string $html): HTMLDocument
{
    return HTMLDocument::createFromString("<!DOCTYPE html><body>$html</body>", LIBXML_NOERROR, 'UTF-8');
}

/** What a person reads on the page: the lines of a paragraph below each other, an empty line between two paragraphs. */
function shownText(string $html): string
{
    return trim((string) pageOf(str_replace("</p>\n<p>", "</p>\n\n<p>", $html))->body?->textContent);
}

/**
 * The elements of the page with what they are in, and where the links go.
 *
 * @return list<string>
 */
function shownElements(string $html): array
{
    $elements = [];
    foreach (pageOf($html)->querySelectorAll('body *') as $element) {
        $elements[] = "{$element->parentElement?->localName}>{$element->localName} {$element->getAttribute('href')}";
    }

    return $elements;
}

function expectSafe(string $markdown): string
{
    $html = safeHtml($markdown);
    $page = pageOf($html);
    $again = (string) $page->body?->innerHTML;

    expect($html)->toMatch(SAFE_HTML)
        // The characters that stand in for others while the text is parsed never come out.
        ->and($html)->not->toMatch('/[\x{FDD0}-\x{FDEF}]|%EF%B7/iu')
        ->and(shownElements($again))->toBe(shownElements($html))
        ->and($page->querySelectorAll('a a')->length)->toBe(0)
        ->and(shownElements($html))->each->not->toMatch('/^(?:html|head)>|(?:java|vb)script:|data:/i');

    return $html;
}

it('lets nothing of an attack through', function (string $payload) {
    expectSafe($payload);
})->with(array_map(fn (string $payload): array => [$payload], XssPayloads::all()))->group('sec');

it('lets nothing through when attacks, formatting and text are mixed, and loses no word', function () {
    mt_srand(20261225);
    $pieces = [
        ...array_values(XssPayloads::all()),
        '*', '**', '_', '__', '~', '~~', '~~~', '`', '```', '>', '> ', '>>', '- ', '* ', '+ ', '1. ', '7) ', '#', '[', ']', '](', ']:', ')', '(', '!', '![',
        '<', '</', '/>', '<!--', '-->', '<!', '<?', ']]>', '&', '&lt;', '&#', ';', '"', "'", '\\', '\\\\', '|', '---', '===', "\n", "\n\n", "\r\n", "\t", '    ',
        'https://', 'http://a.test/', 'www.', 'mailto:', 'javascript:', 'a@b.test', '@', ':', '//', "\0", "\u{FDD0}", "\u{FDD2}", "\u{200B}", "\u{202E}", 'ế', '👍',
    ];

    foreach (range(1, 1500) as $round) {
        $markdown = '';
        $words = [];
        foreach (range(1, mt_rand(2, 14)) as $position) {
            // A space on both sides, so the word is never inside an address, which is not shown.
            $words[] = $word = "w{$round}x{$position}w";
            $markdown .= $pieces[mt_rand(0, count($pieces) - 1)].(mt_rand(0, 2) === 0 ? '' : ' ').(mt_rand(0, 1) === 0 ? " $word " : '');
        }

        $html = expectSafe($markdown);
        $shown = shownText($html);
        foreach ($words as $word) {
            // One word alone behind the marks of a block of code is the name of a language, which is not shown.
            if (str_contains($markdown, " $word ") && preg_match("/`{3,}[ \t]*{$word}[ \t]*(?:[\r\n]|$)/D", $markdown) !== 1) {
                expect($shown)->toContain($word);
            }
        }
    }
})->group('sec');

it('writes the formatting that people may use', function (string $markdown, string $html) {
    expect(expectSafe($markdown))->toBe($html);
})->with([
    'bold' => ['Rất **gấp** nhé', "<p>Rất <strong>gấp</strong> nhé</p>\n"],
    'bold with underscores' => ['Rất __gấp__ nhé', "<p>Rất <strong>gấp</strong> nhé</p>\n"],
    'italic' => ['*nghiêng* và _nghiêng_', "<p><em>nghiêng</em> và <em>nghiêng</em></p>\n"],
    'struck through' => ['~~bỏ~~', "<p><del>bỏ</del></p>\n"],
    'one in another' => ['**đậm _và nghiêng_**', "<p><strong>đậm <em>và nghiêng</em></strong></p>\n"],
    'code' => ['Chạy `a < b && c`', "<p>Chạy <code>a &lt; b &amp;&amp; c</code></p>\n"],
    'code keeps its characters' => ['`20*30*40 ~5 [a]: b [c](d) \\\\server >1`', "<p><code>20*30*40 ~5 [a]: b [c](d) \\\\server &gt;1</code></p>\n"],
    'a block of code' => ["```php\n\$a = 1 * 2;\n\n    <b>\n```", "<pre><code>\$a &#61; 1 * 2;\n\n    &lt;b&gt;\n</code></pre>\n"],
    'a list' => ["- một\n- hai", "<ul>\n<li>một</li>\n<li>hai</li>\n</ul>\n"],
    'a list with stars and plus signs' => ["* một\n\n+ hai", "<ul>\n<li>một</li>\n</ul>\n<ul>\n<li>hai</li>\n</ul>\n"],
    'a list in a list' => ["- một\n  - hai", "<ul>\n<li>một\n<ul>\n<li>hai</li>\n</ul>\n</li>\n</ul>\n"],
    'a numbered list' => ["1. một\n2. hai", "<ol>\n<li value=\"1\">một</li>\n<li value=\"2\">hai</li>\n</ol>\n"],
    'a quote' => ["> trích\n\ntrả lời", "<blockquote>\n<p>trích</p>\n</blockquote>\n<p>trả lời</p>\n"],
    'a line below a line' => ["dòng một\ndòng hai", "<p>dòng một<br />\ndòng hai</p>\n"],
    'line ends of Windows' => ["dòng một\r\ndòng hai", "<p>dòng một<br />\ndòng hai</p>\n"],
    'paragraphs' => ["một\n\nhai", "<p>một</p>\n<p>hai</p>\n"],
    'a character written with a backslash' => ['\\*không nghiêng\\*, a\\_b, 1\\. x', "<p>*không nghiêng*, a_b, 1. x</p>\n"],
    'beside brackets and other signs' => ['(**gấp!**), "*x*", **Lưu ý:** *a*, (*b*).', "<p>(<strong>gấp!</strong>), &#34;<em>x</em>&#34;, <strong>Lưu ý:</strong> <em>a</em>, (<em>b</em>).</p>\n"],
    'between two folders' => ['D:\\a **gấp** E:\\b', "<p>D:\\a <strong>gấp</strong> E:\\b</p>\n"],
    'words that are both beside a sign' => ['**A**/**B**, *a*,*b*', "<p><strong>A</strong>/<strong>B</strong>, <em>a</em>,<em>b</em></p>\n"],
    'behind a folder' => ['\\\\server\\a b\\c.xlsx **gấp**', "<p>\\\\server\\a b\\c.xlsx <strong>gấp</strong></p>\n"],
    'nothing' => ['', ''],
    'only spaces' => [" \n\t\n ", ''],
])->group('sec');

it('shows everyday text as it was typed', function (string $typed) {
    $html = expectSafe($typed);

    expect(shownText($html))->toBe($typed)
        ->and($html)->toMatch('~^<p>(?:[^<]|<br />|</p>\n<p>)*</p>\n$~D');
})->with([
    'a size' => '20*30*40 cm, 2**3**4',
    'a formula' => 'Thành tiền = SL*ĐG*(1+VAT), 5%*200*3',
    'a formula with brackets' => '(ĐG-CK)*SL*(1+VAT); (a+b)*(c+d)*(e+f)',
    'a note' => "Giá (*) chưa gồm VAT, phí (**) tính riêng\n(*) áp dụng từ 1/1\n[*] bắt buộc, [*] tự chọn",
    'places to fill in' => 'Họ tên:______, ngày:___, tháng:___, năm:____',
    'hidden numbers' => 'Thẻ ****1234, 5678****90, pin:****, mã:****, ***-***-123, lương: **.***',
    'a date to fill in' => 'Ngày __/__/2026, đến __/__/____',
    'boxes to fill in' => '[__] Đồng ý [__] Không',
    'all files' => 'gõ *.* rồi xoá *.*',
    'faces' => '*_* đẹp quá *_*, (*^_^*) (*^_^*)',
    'lines of spaced marks' => "Trên\n- - -\nGiữa\n* * * *\nDưới",
    'names of many files' => 'Xoá /var/log/*.log và /tmp/*.txt, src/**/*.php, test/**/*.php, *.docx',
    'stars of a hotel' => 'Khách sạn 5*, phòng 3* giá 2*3 triệu',
    'spaces around a star' => '20 * 30 * 40',
    'about' => 'Khoảng ~5 triệu, ~6 ngày',
    'a range' => 'Từ 5~7 ngày, 8~10 ngày',
    'more than' => ">10 triệu\n>=5 người\n>>20%",
    'arrows' => 'A -> B => C <- D <= E',
    'a label' => "[Ghi chú]: đã xong\n[Lưu ý]:gọi khách\n[Gấp](Thứ 6)\n[1] (xem dưới)",
    'a label with one word' => "[Ghi chú]: xong\n[Giá]:500",
    'boxes' => "[ ] chưa làm\n[x] đã làm",
    'number signs' => "# 1 ưu tiên\n#123 lỗi đăng nhập\n## Việc",
    'lines' => "Trên\n---\nGiữa\n===\n***\n___\nDưới",
    'a decorated title' => "~~~ Chúc mừng ~~~\nsinh nhật chị Lan",
    'a table' => "| Tên | SL |\n| --- | --- |\n| Bút | 5 |",
    'a network folder' => '\\\\server\\chung\\Báo cáo, "\\\\192.168.1.5\\KeToan"',
    'a folder' => 'D:\\Data\\2026\\Báo cáo',
    'folders whose names start with a sign' => 'D:\\_Cũ\\(2026)\\#1\\-x\\~y và C:\\Users\\Nam\\.ssh\\*_a_*',
    'folders behind other signs' => 'Đường dẫn:D:\\_Cũ\\x, path=D:\\_Cũ, %APPDATA%\\.minecraft, .\\_a\\.b, ..\\..\\_c',
    'folders with spaces in their names' => '\\\\server\\Phòng Nhân sự\\_Lưu trữ\\[x](y)\\a.xlsx',
    'a folder at the end of a line' => "Xem D:\\Data\\\nnhé",
    'names of files' => 'bao_cao_thang_12.xlsx, anh_1.png',
    'tags' => '<b>không đậm</b> <script>x</script> <3 a<b b>c <Tên:Nam> <ten:nam>',
    'an HTML comment' => 'a <!-- ghi chú --> b',
    'references' => 'A &amp; B &lt;b&gt; &copy; &#35;',
    'braces' => '{{ ten }} {% if %} ${x} @{y}',
    'signs' => 'a+b=c; 50%; $65; 1.500.000đ; a@b; `; ^; |; "a" \'b\' “c” ＜d＞',
    'emoji' => 'Tuyệt 👍🏽 👨‍👩‍👧 🇻🇳',
    'paragraphs' => "Chào chị,\n\nEm gửi file.\nCảm ơn chị",
])->group('sec');

it('does not make code of a line that starts with spaces', function () {
    expect(expectSafe("Kính gửi:\n\n    Phòng nhân sự\n\n\tPhòng kế toán"))->toBe("<p>Kính gửi:</p>\n<p>Phòng nhân sự</p>\n<p>Phòng kế toán</p>\n");
})->group('sec');

it('keeps the number that was typed in front of an item', function (string $markdown, array $numbers) {
    $page = pageOf(expectSafe($markdown));

    expect(array_map(fn ($item): ?string => $item->getAttribute('value'), iterator_to_array($page->querySelectorAll('li'))))->toBe($numbers);
})->with([
    'in order' => ["1. a\n2. b\n3. c", ['1', '2', '3']],
    'with gaps' => ["2. xong\n5. chưa\n9. bỏ", ['2', '5', '9']],
    'counting down' => ["3) a\n2) b\n1) c", ['3', '2', '1']],
    'from zero' => ["0. a\n1. b", ['0', '1']],
    // The way people who know Markdown write a list: the same number everywhere, and the page counts on.
    'the same number' => ["1. a\n1. b\n1. c", ['1', null, null]],
    'a list in a list' => ["4. a\n   1. b\n   3. c\n5. d", ['4', '1', '3', '5']],
    'without numbers' => ["- a\n- b", [null, null]],
])->group('sec');

it('shows the words behind the marks of a block of code, except the name of a language', function (string $markdown, string $code) {
    expect(pageOf(expectSafe($markdown))->querySelector('pre code')?->textContent)->toBe($code);
})->with([
    'a language' => ["```js\nx\n```", "x\n"],
    'a language with signs' => ["```c++\nx\n```", "x\n"],
    'no language' => ["```\nx\n```", "x\n"],
    'words' => ["```Lỗi khi lưu: 20*30\ntại dòng 5\n```", "Lỗi khi lưu: 20*30\ntại dòng 5\n"],
    'not closed' => ["```\nx\n\n**y**", "x\n\n**y**\n"],
])->group('sec');

it('makes a link of an address, and only of http, https and mail', function (string $markdown, ?string $href, string $text) {
    $page = pageOf(expectSafe($markdown));

    expect($page->querySelector('a')?->getAttribute('href'))->toBe($href)
        ->and($page->querySelector('a')?->textContent)->toBe($href === null ? null : $text)
        ->and($href === null ? trim((string) $page->body?->textContent) : $text)->toBe($text);
})->with([
    'with a text' => ['[Báo cáo](https://a.test/x?y=1&z=2)', 'https://a.test/x?y=1&z=2', 'Báo cáo'],
    'http' => ['[a](http://a.test)', 'http://a.test', 'a'],
    'capitals' => ['[a](HTTPS://a.test/X)', 'https://a.test/X', 'a'],
    'mail' => ['[a](mailto:nam@a.test)', 'mailto:nam@a.test', 'a'],
    'brackets in the address' => ['[a](https://a.test/x_(y))', 'https://a.test/x_(y)', 'a'],
    'only the address' => ['Xem https://a.test/x?y=1&z=2.', 'https://a.test/x?y=1&z=2', 'https://a.test/x?y=1&z=2'],
    'characters that are syntax elsewhere' => ['https://a.test/~nam/20*30*40/a~b/x_y_z', 'https://a.test/~nam/20*30*40/a~b/x_y_z', 'https://a.test/~nam/20*30*40/a~b/x_y_z'],
    'in pointed brackets' => ['Xem <https://a.test/x>, nhé', 'https://a.test/x', 'https://a.test/x'],
    'without the protocol' => ['Xem www.a.test/x nhé', 'https://www.a.test/x', 'www.a.test/x'],
    'a mail address' => ['Gửi nam.dao@a.test nhé', 'mailto:nam.dao@a.test', 'nam.dao@a.test'],
    'an address between two folders' => ['D:\\a từ www.a.test/x_y rồi E:\\b', 'https://www.a.test/x_y', 'www.a.test/x_y'],
    'a text with an address between two folders' => ['D:\\a [giá](https://a.test/x_y) E:\\b', 'https://a.test/x_y', 'giá'],
    'a mail address between two backslashes' => ['Log ở D:\\log, gửi nguyen_van_a@a.test, dùng \\n', 'mailto:nguyen_van_a@a.test', 'nguyen_van_a@a.test'],
    'a mail address with many underscores' => ['nguyen___van@a.test', 'mailto:nguyen___van@a.test', 'nguyen___van@a.test'],
    'letters with separate marks' => ["https://a.test/ta\u{0300}i-lie\u{0323}\u{0302}u", 'https://a.test/tài-liệu', 'https://a.test/tài-liệu'],
    'a mail address in pointed brackets' => ['Nam <nam@a.test>', 'mailto:nam@a.test', 'nam@a.test'],
    'a script' => ['[a](javascript:alert(1))', null, '[a](javascript:alert(1))'],
    'data' => ['[a](data:text/html,x)', null, '[a](data:text/html,x)'],
    'another protocol' => ['Tải ftp://a.test/x', null, 'Tải ftp://a.test/x'],
    'a file' => ['[a](file:///etc/passwd)', null, '[a](file:///etc/passwd)'],
    'a page of the application' => ['[a](/api/v1/logout)', null, '[a](/api/v1/logout)'],
    'the protocol of the page' => ['[a](//evil.test)', null, '[a](//evil.test)'],
    'no address' => ['[a]()', null, '[a]()'],
    'an own protocol in pointed brackets' => ['<zalo:123>', null, '<zalo:123>'],
])->group('sec');

it('keeps the words around an address in pointed brackets', function () {
    expect(shownText(safeHtml('Nam <nam@a.test>, Lan <lan@a.test>')))->toBe('Nam <nam@a.test>, Lan <lan@a.test>');
})->group('sec');

it('never loads anything from elsewhere: a picture stays a link', function () {
    $html = expectSafe('![ảnh](https://a.test/pixel.gif?who=1)');

    expect($html)->toBe('<p>!<a href="https://a.test/pixel.gif?who&#61;1" rel="noopener noreferrer nofollow" target="_blank">ảnh</a></p>'."\n");
})->group('sec');

it('shows a long text to its end', function (string $piece) {
    $markdown = mb_substr(str_repeat($piece, 10000), 0, 9990)."\n\nHết bài";

    expect(shownText(expectSafe($markdown)))->toEndWith('Hết bài')
        ->and(mb_strlen(shownText(safeHtml($markdown))))->toBeGreaterThan(9500);
})->with(['Vietnamese' => 'Kế hoạch tuần này của phòng kinh doanh. ', 'four bytes a character' => '👍', 'one word' => 'ế'])->group('sec');

it('leaves lists and quotes that are too deep as text', function () {
    $html = expectSafe(str_repeat('> ', 30).'chữ');

    expect(substr_count($html, '<blockquote>'))->toBe(20)->and(shownText($html))->toBe(str_repeat('> ', 10).'chữ');
})->group('sec');

it('drops the characters that Unicode keeps for programs, and never reads one as another character', function () {
    expect(safeHtml("a\u{FDD0}b \u{FDD0}c\u{FDD0} \u{FDD3}script\u{FDD4}"))->toBe("<p>ab c script</p>\n");
})->group('sec');

it('never lets a NUL out, and refuses text that is not UTF-8', function () {
    expect(safeHtml("a\0b [c\0](https://a.test/\0) `\0`"))->not->toContain("\0")
        ->and(fn () => safeHtml("a\xC3\x28"))->toThrow(UnexpectedEncodingException::class);
})->group('sec');

it('stays fast and small for a text made to be slow', function (string $markdown) {
    $markdown = mb_substr($markdown, 0, 10000);
    safeHtml('warm');

    $start = hrtime(true);
    $html = expectSafe($markdown);
    $seconds = (hrtime(true) - $start) / 1e9;

    // The bound is wide, for a slow machine that also measures coverage; what it finds is work that grows with the square.
    expect($seconds)->toBeLessThan(3.0)
        ->and(strlen($html))->toBeLessThan(400_000)
        ->and(memory_get_peak_usage())->toBeLessThan(400 * 1024 * 1024);
})->with([
    'quotes in quotes' => fn () => str_repeat('>', 10000),
    'quotes in quotes, spaces' => fn () => str_repeat('> ', 5000).'a',
    'lists in lists' => fn () => str_repeat('- ', 5000).'a',
    'lists in lists, over lines' => fn () => implode("\n", array_map(fn (int $depth): string => str_repeat('  ', $depth).'- a', range(0, 97))),
    'open brackets' => fn () => str_repeat('[', 10000),
    'brackets in brackets' => fn () => str_repeat('[', 5000).str_repeat(']', 5000),
    'links in links' => fn () => str_repeat('[', 2500).'a'.str_repeat('](https://a.test)', 440),
    'stars' => fn () => str_repeat('*', 10000),
    'stars and words' => fn () => str_repeat('*a ', 3333),
    'stars that open and close' => fn () => str_repeat('*a* ', 2500),
    'emphasis of many kinds' => fn () => str_repeat('*a _b **c __d ~~e ', 600),
    'emphasis that does not match' => fn () => str_repeat('a**b_c* ', 1250),
    'backticks of all lengths' => fn () => implode('a', array_map(fn (int $length): string => str_repeat('`', $length), range(1, 139))),
    'pointed brackets' => fn () => str_repeat('<', 10000),
    'addresses' => fn () => str_repeat('www.a.', 1666),
    'addresses with brackets' => fn () => str_repeat('https://a.test/(', 625),
    'mail addresses' => fn () => str_repeat('a@', 5000),
    'mail addresses, dots' => fn () => 'a@'.str_repeat('a.', 4999),
    'references' => fn () => "[a]: https://a.test/\n\n".str_repeat('[a]', 3000),
    'backslashes' => fn () => str_repeat('\\', 10000),
    'spaces' => fn () => 'a'.str_repeat(' ', 9998).'b',
    'closing brackets and spaces' => fn () => str_repeat('](', 2500).str_repeat(' ', 5000),
    'numbered items' => fn () => implode("\n", array_map(fn (int $number): string => "$number. a", range(1, 1200))),
    'entities' => fn () => str_repeat('&', 10000),
    'quotation marks' => fn () => str_repeat('"', 10000),
])->group('sec');
