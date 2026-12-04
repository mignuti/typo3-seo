<?php

declare(strict_types=1);

namespace Mignuti\Seo\Analysis;

/**
 * Approximate rendered width of a text in Arial (the font of Google's result page), from the advance widths of the
 * Arial/Helvetica metrics (units per 1000 em). Title: 20 px, description: 14 px. The same table is handed to the
 * JavaScript snippet preview, so check and preview agree.
 */
final class PixelWidth
{
    public const TITLE_PX = 20;
    public const DESCRIPTION_PX = 14;
    private const FALLBACK = 556;
    /** Emoji, CJK and other wide characters (from U+2E80): about one em; joiners and variation selectors: none. */
    private const WIDE = 1000;

    /** @var array<string, int> */
    private const WIDTHS = [
        ' ' => 278, '!' => 278, '"' => 355, '#' => 556, '$' => 556, '%' => 889, '&' => 667, "'" => 191, '(' => 333,
        ')' => 333, '*' => 389, '+' => 584, ',' => 278, '-' => 333, '.' => 278, '/' => 278, '0' => 556, '1' => 556,
        '2' => 556, '3' => 556, '4' => 556, '5' => 556, '6' => 556, '7' => 556, '8' => 556, '9' => 556, ':' => 278,
        ';' => 278, '<' => 584, '=' => 584, '>' => 584, '?' => 556, '@' => 1015, 'A' => 667, 'B' => 667, 'C' => 722,
        'D' => 722, 'E' => 667, 'F' => 611, 'G' => 778, 'H' => 722, 'I' => 278, 'J' => 500, 'K' => 667, 'L' => 556,
        'M' => 833, 'N' => 722, 'O' => 778, 'P' => 667, 'Q' => 778, 'R' => 722, 'S' => 667, 'T' => 611, 'U' => 722,
        'V' => 667, 'W' => 944, 'X' => 667, 'Y' => 667, 'Z' => 611, '[' => 278, '\\' => 278, ']' => 278, '^' => 469,
        '_' => 556, '`' => 333, 'a' => 556, 'b' => 556, 'c' => 500, 'd' => 556, 'e' => 556, 'f' => 278, 'g' => 556,
        'h' => 556, 'i' => 222, 'j' => 222, 'k' => 500, 'l' => 222, 'm' => 833, 'n' => 556, 'o' => 556, 'p' => 556,
        'q' => 556, 'r' => 333, 's' => 500, 't' => 278, 'u' => 556, 'v' => 500, 'w' => 722, 'x' => 500, 'y' => 500,
        'z' => 500, '{' => 334, '|' => 260, '}' => 334, '~' => 584,
        'ä' => 556, 'ö' => 556, 'ü' => 556, 'Ä' => 667, 'Ö' => 778, 'Ü' => 722, 'ß' => 611, 'é' => 556, 'è' => 556,
        'á' => 556, 'à' => 556, 'ó' => 556, 'ç' => 500, 'É' => 667, '–' => 556, '—' => 1000, '„' => 333, '“' => 333,
        '”' => 333, '‘' => 222, '’' => 222, '…' => 1000, '·' => 278, '€' => 556, '»' => 556, '«' => 556,
        '©' => 737, '®' => 737, '§' => 556, '°' => 400, '•' => 350,
    ];

    /** Width in pixels at the given font size. */
    public static function measure(string $text, int $fontPx): int
    {
        $units = 0;
        foreach (mb_str_split($text) as $char) {
            $units += self::WIDTHS[$char] ?? self::unknown($char);
        }

        return (int) round($units * $fontPx / 1000);
    }

    private static function unknown(string $char): int
    {
        $cp = mb_ord($char, 'UTF-8');
        if ($cp === 0x200D || ($cp >= 0xFE00 && $cp <= 0xFE0F) || ($cp >= 0x1F3FB && $cp <= 0x1F3FF) || $cp === 0x200B) {
            return 0;
        }

        return $cp >= 0x2E80 ? self::WIDE : self::FALLBACK;
    }

    /** @return array<string, int> table for the JavaScript preview (char → units) */
    public static function table(): array
    {
        return self::WIDTHS + ['_fallback' => self::FALLBACK, '_wide' => self::WIDE];
    }
}
