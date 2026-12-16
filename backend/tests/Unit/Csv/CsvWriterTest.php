<?php

use App\Shared\Support\Csv\CsvCell;
use App\Shared\Support\Csv\CsvLimits;
use App\Shared\Support\Csv\CsvReader;
use App\Shared\Support\Csv\CsvWriter;

// Task P2-08, step 8.1: writing a CSV that somebody will open in a spreadsheet. Nothing a person typed may become a formula.

/**
 * @param  list<list<mixed>>  $rows
 */
function csvWritten(array $rows, bool $bom = true): string
{
    $stream = fopen('php://memory', 'r+') ?: throw new RuntimeException('No stream.');
    $writer = new CsvWriter($stream, $bom);
    foreach ($rows as $row) {
        $writer->write($row);
    }
    rewind($stream);
    $content = (string) stream_get_contents($stream);
    fclose($stream);

    return $content;
}

it('starts with a byte order mark so a spreadsheet shows Vietnamese letters right, and ends every row with CRLF', function () {
    $content = csvWritten([['code', 'name'], ['E-1', 'Nguyễn Thị Ánh']]);

    expect(str_starts_with($content, "\xEF\xBB\xBF"))->toBeTrue()
        // (A cell with a space in it is quoted: harmless, and what fputcsv does.)
        ->and(substr($content, 3))->toBe("code,name\r\nE-1,\"Nguyễn Thị Ánh\"\r\n")
        ->and(csvWritten([['a']], bom: false))->toBe("a\r\n");
});

it('quotes a cell that needs it: a comma, a quote, a line break', function () {
    expect(csvWritten([['Doe, Jane', 'say "hi"', "two\nlines", 'plain']], bom: false))->toBe("\"Doe, Jane\",\"say \"\"hi\"\"\",\"two\nlines\",plain\r\n");
});

it('puts a quote in front of text a spreadsheet would take for a formula, and in front of nothing else', function (string $text, string $written) {
    expect(CsvCell::safe($text))->toBe($written);
})->with([
    'equals' => ['=SUM(A1:A9)', "'=SUM(A1:A9)"],
    'plus' => ['+84901234567', "'+84901234567"],
    'minus' => ['-2+3', "'-2+3"],
    'at' => ['@SUM(1)', "'@SUM(1)"],
    'tab' => ["\t=1", "'\t=1"],
    'carriage return' => ["\r=1", "'\r=1"],
    'line feed' => ["\n=1", "'\n=1"],
    'a hyperlink formula' => ['=HYPERLINK("http://evil.test","click")', "'=HYPERLINK(\"http://evil.test\",\"click\")"],
    'a formula inside is no formula' => ['a=b', 'a=b'],
    'a space first is not a formula start' => [' =1', ' =1'],
    'text' => ['Nguyễn', 'Nguyễn'],
    'a name with a dash inside' => ['Anne-Marie', 'Anne-Marie'],
    'nothing' => ['', ''],
]);

it('leaves numbers, and says nothing for null: an amount is not text, and a negative one is not a formula', function () {
    expect(CsvCell::safe(15000000))->toBe(15000000)
        ->and(CsvCell::safe(-5))->toBe(-5)
        ->and(CsvCell::safe(2.5))->toBe(2.5)
        ->and(CsvCell::safe(null))->toBe('')
        ->and(CsvCell::safe(true))->toBe(1)
        ->and(CsvCell::safe(false))->toBe(0);
});

it('writes the safe cells, so no row of a file can hold a formula', function () {
    $content = csvWritten([['=cmd|calc', '+1', '-1', '@x', 42, -7]], bom: false);

    expect($content)->toBe("'=cmd|calc,'+1,'-1,'@x,42,-7\r\n");
});

it('writes a backslash as it is, and what it writes is read back as it was', function () {
    $rows = [['code', 'name', 'note'], ['E-1', 'Ng\\"', 'C:\\path\\'], ['E-2', "Doe, \"Jane\"\nSecond line", 'Nguyễn Thị Ánh']];

    $document = CsvReader::read(csvWritten($rows), new CsvLimits(100000, 100));

    expect($document->headers)->toBe(['code', 'name', 'note'])
        ->and($document->rows)->toBe([2 => ['E-1', 'Ng\\"', 'C:\\path\\'], 3 => ['E-2', "Doe, \"Jane\"\nSecond line", 'Nguyễn Thị Ánh']]);
});

it('writes many rows one after another without holding them', function () {
    $stream = fopen('php://memory', 'r+') ?: throw new RuntimeException('No stream.');
    $writer = new CsvWriter($stream);
    foreach (range(1, 20000) as $n) {
        $writer->write(["E-{$n}", "Employee {$n}"]);
    }

    expect(ftell($stream))->toBeGreaterThan(20000 * 10);
    fclose($stream);
});
