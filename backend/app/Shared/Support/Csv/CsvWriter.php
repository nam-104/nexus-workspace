<?php

namespace App\Shared\Support\Csv;

use Closure;
use SplFileObject;
use SplTempFileObject;

/**
 * Writes CSV to a stream, one row at a time (so an export of many rows is never held in memory): UTF-8 with a byte order
 * mark (Excel needs it to show Vietnamese letters right), comma separated, rows ended by CRLF, no escape character, and
 * every cell through CsvCell so a formula cannot get into the file.
 */
final class CsvWriter
{
    private const BOM = "\xEF\xBB\xBF";

    /**
     * @param  resource|SplFileObject  $stream
     */
    public function __construct(private $stream, bool $bom = true)
    {
        if ($bom) {
            $this->stream instanceof SplFileObject ? $this->stream->fwrite(self::BOM) : fwrite($this->stream, self::BOM);
        }
    }

    /**
     * The file that $fill writes, as a string, kept in memory only: nothing of it, confidential columns included, ever
     * touches the disk.
     *
     * @param  Closure(self): void  $fill
     */
    public static function toString(Closure $fill, bool $bom = true): string
    {
        $file = new SplTempFileObject(-1);
        $fill(new self($file, $bom));

        $size = $file->ftell();
        $file->rewind();

        return $size === false || $size === 0 ? '' : (string) $file->fread($size);
    }

    /**
     * @param  list<mixed>  $cells
     */
    public function write(array $cells): void
    {
        $safe = array_map(CsvCell::safe(...), $cells);

        if ($this->stream instanceof SplFileObject) {
            $this->stream->fputcsv($safe, ',', '"', '', "\r\n");

            return;
        }

        fputcsv($this->stream, $safe, ',', '"', '', "\r\n");
    }
}
