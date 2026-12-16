<?php

namespace App\Shared\Support\Csv;

/**
 * Writes CSV to a stream, one row at a time (so an export of many rows is never held in memory): UTF-8 with a byte order
 * mark (Excel needs it to show Vietnamese letters right), comma separated, rows ended by CRLF, no escape character, and
 * every cell through CsvCell so a formula cannot get into the file.
 */
final class CsvWriter
{
    private const BOM = "\xEF\xBB\xBF";

    /**
     * @param  resource  $stream
     */
    public function __construct(private $stream, bool $bom = true)
    {
        if ($bom) {
            fwrite($this->stream, self::BOM);
        }
    }

    /**
     * @param  list<mixed>  $cells
     */
    public function write(array $cells): void
    {
        fputcsv($this->stream, array_map(CsvCell::safe(...), $cells), ',', '"', '', "\r\n");
    }
}
