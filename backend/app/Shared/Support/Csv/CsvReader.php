<?php

namespace App\Shared\Support\Csv;

use App\Shared\Exceptions\BusinessException;
use SplTempFileObject;

/**
 * Reads a CSV file that a person uploaded. The content is checked, not the name of the file: it has to be text in UTF-8
 * (a byte order mark is dropped), within the limits, with a header. Comma separated, quotes doubled inside a quoted
 * cell, and no escape character: a backslash is just a character (the escape that PHP assumes by default is switched off).
 *
 * Every refusal is a BusinessException 422 with its own code, so a screen can say what is wrong with the file:
 * csv_too_large, csv_binary, csv_not_utf8, csv_empty, csv_bad_header, csv_too_many_rows.
 */
final class CsvReader
{
    private const BOM = "\xEF\xBB\xBF";

    /** More columns than any sheet of employees has; a header wider than this is not one. */
    private const MAX_COLUMNS = 100;

    /**
     * @throws BusinessException
     */
    public static function read(string $content, CsvLimits $limits): CsvDocument
    {
        if (strlen($content) > $limits->maxBytes) {
            throw new BusinessException('csv_too_large', 'The file is larger than '.self::megabytes($limits->maxBytes).' MB.', 422);
        }

        $content = self::utf8($content);

        // Held in memory only (-1): the content may be salaries and ID numbers, and none of it is written to a disk here.
        $file = new SplTempFileObject(-1);
        $file->fwrite($content);
        $file->rewind();

        $headers = self::headers($file);
        $rows = [];
        $number = 1;

        while (! $file->eof()) {
            $cells = $file->fgetcsv(',', '"', '');
            if ($cells === false || $cells === null) {
                break;
            }
            $number++;
            // A blank line is one record with no cell at all.
            if ($cells === [null]) {
                continue;
            }
            if (count($rows) >= $limits->maxRows) {
                throw new BusinessException('csv_too_many_rows', "The file has more than {$limits->maxRows} rows.", 422);
            }
            $rows[$number] = array_map(fn (?string $cell): string => (string) $cell, $cells);
        }

        return new CsvDocument($headers, $rows);
    }

    /** The content as UTF-8 text without a byte order mark, or the refusal. */
    private static function utf8(string $content): string
    {
        // UTF-16 is what Excel's "Unicode text" gives; saying so is kinder than "not UTF-8".
        if (str_starts_with($content, "\xFF\xFE") || str_starts_with($content, "\xFE\xFF")) {
            throw new BusinessException('csv_not_utf8', 'The file is UTF-16. Save it as CSV UTF-8 and upload it again.', 422);
        }
        if (str_starts_with($content, self::BOM)) {
            $content = substr($content, 3);
        }
        if (str_contains($content, "\0")) {
            throw new BusinessException('csv_binary', 'The file is not a text file.', 422);
        }
        if (! mb_check_encoding($content, 'UTF-8')) {
            throw new BusinessException('csv_not_utf8', 'The file is not UTF-8. Save it as CSV UTF-8 and upload it again.', 422);
        }
        if (trim($content) === '') {
            throw new BusinessException('csv_empty', 'The file is empty.', 422);
        }

        return $content;
    }

    /**
     * @return list<string>
     */
    private static function headers(SplTempFileObject $file): array
    {
        $cells = $file->fgetcsv(',', '"', '');
        if ($cells === false || $cells === null || $cells === [null]) {
            throw new BusinessException('csv_bad_header', 'The first row has to be the names of the columns.', 422);
        }
        if (count($cells) > self::MAX_COLUMNS) {
            throw new BusinessException('csv_bad_header', 'The header has too many columns.', 422);
        }

        $headers = [];
        foreach ($cells as $cell) {
            $name = mb_strtolower(trim((string) $cell));
            if ($name === '') {
                throw new BusinessException('csv_bad_header', 'A column of the header has no name.', 422);
            }
            if (in_array($name, $headers, true)) {
                throw new BusinessException('csv_bad_header', "The column [{$name}] is in the header twice.", 422);
            }
            $headers[] = $name;
        }

        return $headers;
    }

    private static function megabytes(int $bytes): string
    {
        return rtrim(rtrim(number_format($bytes / 1048576, 1, '.', ''), '0'), '.');
    }
}
