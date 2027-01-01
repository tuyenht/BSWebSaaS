<?php

declare(strict_types=1);

namespace App\Modules\Admin\Support\Export;

use RuntimeException;

/**
 * The console's spreadsheet files: tab-separated, UTF-16LE with a byte-order mark, which Excel opens in
 * separate columns with the Vietnamese letters whatever the Windows regional format is (a comma file
 * collapses into one column where the list separator is not a comma, as in Vietnamese).
 *
 * A cell that starts with = + - @, a tab or a carriage return gets a leading apostrophe, so a
 * spreadsheet shows the text instead of running it as a formula.
 */
final class SpreadsheetText
{
    /** Written first, before anything can fail: the line that ends a failed file is UTF-16LE too. */
    public const string BOM = "\xFF\xFE";

    /** A cell as a spreadsheet must take it: text, never a formula. */
    public static function cell(string $value): string
    {
        return $value !== '' && in_array($value[0], ['=', '+', '-', '@', "\t", "\r"], true) ? "'".$value : $value;
    }

    /**
     * One line: tab-separated and ending in CR LF (as Excel writes its own Unicode text), a cell with a
     * tab, quote or line break quoted, then converted from UTF-8 to UTF-16LE (the line is built in
     * memory first, so the response stream needs no filter).
     *
     * @param  resource  $out
     * @param  list<string>  $cells
     * @return bool whether the whole line was written
     */
    public static function put($out, array $cells): bool
    {
        $buffer = fopen('php://memory', 'w+b');
        if ($buffer === false) {
            throw new RuntimeException('Cannot open the memory buffer for a line of the file.');
        }
        fputcsv($buffer, array_map(self::cell(...), $cells), "\t", '"', '', "\r\n");
        rewind($buffer);
        $line = (string) stream_get_contents($buffer);
        fclose($buffer);

        $line = (string) mb_convert_encoding($line, 'UTF-16LE', 'UTF-8');

        return fwrite($out, $line) === strlen($line);
    }
}
