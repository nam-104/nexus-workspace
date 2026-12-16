<?php

use App\Shared\Exceptions\BusinessException;
use App\Shared\Support\Csv\CsvLimits;
use App\Shared\Support\Csv\CsvReader;

// Task P2-08, step 8.1: reading a CSV file that a person uploaded. What counts is the content, not the name of the file.

const CSV_ROOMY = [100000, 100];

function csvLimits(int $bytes = 100000, int $rows = 100): CsvLimits
{
    return new CsvLimits($bytes, $rows);
}

/**
 * The code and the status of the refusal a file gets, or null when it is read.
 *
 * @return array{0: string, 1: int}|null
 */
function csvRefusal(string $content, ?CsvLimits $limits = null): ?array
{
    try {
        CsvReader::read($content, $limits ?? csvLimits());
    } catch (BusinessException $e) {
        return [$e->errorCode, $e->status];
    }

    return null;
}

it('reads the header and the rows, the rows keyed by their number in the file', function () {
    $document = CsvReader::read("employee_code,full_name\nE-1,Ann\nE-2,Bob\n", csvLimits());

    expect($document->headers)->toBe(['employee_code', 'full_name'])
        // The header is row 1, the first data row is 2.
        ->and($document->rows)->toBe([2 => ['E-1', 'Ann'], 3 => ['E-2', 'Bob']]);
});

it('names the columns in lower case, without the spaces around them', function () {
    expect(CsvReader::read(" Employee_Code , FULL_NAME\nE-1,Ann", csvLimits())->headers)->toBe(['employee_code', 'full_name']);
});

it('drops a byte order mark, and reads CRLF and LF alike, with or without a last line break', function (string $content) {
    $document = CsvReader::read($content, csvLimits());

    expect($document->headers)->toBe(['code', 'name'])->and($document->rows)->toBe([2 => ['E-1', 'Ann'], 3 => ['E-2', 'Bob']]);
})->with([
    'LF' => ["code,name\nE-1,Ann\nE-2,Bob\n"],
    'CRLF' => ["code,name\r\nE-1,Ann\r\nE-2,Bob\r\n"],
    'no last line break' => ["code,name\nE-1,Ann\nE-2,Bob"],
    'byte order mark' => ["\xEF\xBB\xBFcode,name\r\nE-1,Ann\r\nE-2,Bob\r\n"],
]);

it('reads quoted cells: a comma, a doubled quote and a line break inside', function () {
    $document = CsvReader::read("code,name,address\nE-1,\"Doe, Jane\",\"12 \"\"A\"\" Street\nHo Chi Minh\"\nE-2,Bob,x\n", csvLimits());

    expect($document->rows[2])->toBe(['E-1', 'Doe, Jane', "12 \"A\" Street\nHo Chi Minh"])
        // The line break inside a cell does not make a row of its own.
        ->and($document->rows[3])->toBe(['E-2', 'Bob', 'x']);
});

it('takes a backslash as an ordinary character: no escape character is assumed', function () {
    // E-1's name is: quote, Ng, backslash, a doubled quote, quote (the cell Ng\").
    $document = CsvReader::read("code,name\nE-1,\"Ng\\\"\"\"\nE-2,C:\\path\\\n", csvLimits());

    expect($document->rows)->toBe([2 => ['E-1', 'Ng\\"'], 3 => ['E-2', 'C:\\path\\']]);
});

it('takes a backslash in the header as an ordinary character too', function () {
    // The name of the second column ends with a backslash just before the closing quote.
    $document = CsvReader::read("code,\"name\\\"\n1,2\n", csvLimits());

    expect($document->headers)->toBe(['code', 'name\\'])->and($document->rows)->toBe([2 => ['1', '2']]);
});

it('keeps Vietnamese letters as they are', function () {
    expect(CsvReader::read("code,name\nE-1,Nguyễn Thị Hồng Ánh\n", csvLimits())->rows[2][1])->toBe('Nguyễn Thị Hồng Ánh');
});

it('skips a blank line but counts it, so the numbers are the ones a spreadsheet shows', function () {
    $document = CsvReader::read("a,b\n1,2\n\n3,4\n\n", csvLimits());

    expect($document->rows)->toBe([2 => ['1', '2'], 4 => ['3', '4']]);
});

it('gives a row the cells it has, however many the header has: whoever uses it has to look', function () {
    $document = CsvReader::read("a,b,c\n1,2\n1,2,3,4\n,,\n", csvLimits());

    expect($document->rows)->toBe([2 => ['1', '2'], 3 => ['1', '2', '3', '4'], 4 => ['', '', '']]);
});

it('reads a file that has a header and no rows', function () {
    $document = CsvReader::read("a,b\n", csvLimits());

    expect($document->headers)->toBe(['a', 'b'])->and($document->rows)->toBe([]);
});

it('takes the limit of rows to be the data rows, and refuses one more', function () {
    $three = "a\n1\n2\n3\n";
    $four = "a\n1\n2\n3\n4\n";

    expect(csvRefusal($three, csvLimits(rows: 3)))->toBeNull()
        ->and(csvRefusal($four, csvLimits(rows: 3)))->toBe(['csv_too_many_rows', 422]);
});

it('takes the limit of bytes to be the size of the file, and refuses one byte more', function () {
    $content = "a\n".str_repeat('x', 8)."\n";

    expect(csvRefusal($content, csvLimits(bytes: strlen($content))))->toBeNull()
        ->and(csvRefusal($content, csvLimits(bytes: strlen($content) - 1)))->toBe(['csv_too_large', 422]);
});

it('refuses a file that is not text in UTF-8, each with its own code, whatever its name was', function (string $content, string $code) {
    expect(csvRefusal($content))->toBe([$code, 422]);
})->with([
    'a null byte' => ["a,b\n1,\0\n", 'csv_binary'],
    'a binary file' => ["\x89PNG\r\n\x1a\n\0\0\0\rIHDR", 'csv_binary'],
    'Latin-1' => ["name\nJos\xE9\n", 'csv_not_utf8'],
    'a truncated UTF-8 letter' => ["name\nNguy\xE1\xBB\n", 'csv_not_utf8'],
    'UTF-16 little endian' => ["\xFF\xFEa\0,\0b\0\n\0", 'csv_not_utf8'],
    'UTF-16 big endian' => ["\xFE\xFF\0a\0,\0b\0\n", 'csv_not_utf8'],
]);

it('refuses a file with nothing in it', function (string $content) {
    expect(csvRefusal($content))->toBe(['csv_empty', 422]);
})->with(['nothing' => [''], 'only a byte order mark' => ["\xEF\xBB\xBF"], 'only blanks' => ["  \n\r\n \t \n"]]);

it('refuses a header that is not a header', function (string $content) {
    expect(csvRefusal($content))->toBe(['csv_bad_header', 422]);
})->with([
    'a column with no name' => ["a,,c\n1,2,3\n"],
    'a column of spaces' => ["a, ,c\n1,2,3\n"],
    'the same column twice' => ["a,b,a\n1,2,3\n"],
    'the same column twice in another case' => ["Code,name,CODE\n1,2,3\n"],
    'a blank first line' => ["\na,b\n1,2\n"],
    'a header wider than any sheet' => [implode(',', range(1, 101))."\n1\n"],
]);

it('looks at the content and not at the name or the first bytes alone: a file that starts like text but is not, is refused', function () {
    expect(csvRefusal("a,b\n1,2\n".str_repeat('x', 10)."\0"))->toBe(['csv_binary', 422]);
});
