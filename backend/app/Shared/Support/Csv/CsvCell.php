<?php

namespace App\Shared\Support\Csv;

/**
 * What goes into a cell of a CSV that a person will open in a spreadsheet. Text that starts with a character a
 * spreadsheet takes as the start of a formula (= + - @, a tab, a carriage return or a line feed) is read as one when the file is opened
 * (CSV injection), so it gets a quote in front: the spreadsheet shows the text as it was. Numbers are numbers, and are
 * not touched; a negative amount is not text.
 */
final class CsvCell
{
    private const FORMULA_STARTS = ['=', '+', '-', '@', "\t", "\r", "\n"];

    public static function safe(mixed $value): string|int|float
    {
        if ($value === null) {
            return '';
        }
        if (is_bool($value)) {
            return $value ? 1 : 0;
        }
        if (is_int($value) || is_float($value)) {
            return $value;
        }

        $text = (string) $value;

        return $text !== '' && in_array($text[0], self::FORMULA_STARTS, true) ? "'".$text : $text;
    }
}
