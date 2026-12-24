<?php

declare(strict_types=1);

namespace App\Service\Payroll\Filing\Neodes;

/**
 * Text as the technical file writes it (lot 13, § 4), pure: the norm's ISO/IEC 8859-1, less the characters it refuses
 * (cahier technique 2026.1.2, §§ 4.4.2 to 4.4.12). What has a plain equivalent takes it - a curved apostrophe, « œ », a
 * long dash -, what has none becomes a space. A straight apostrophe stays as it is: a value runs from the first quote of
 * its line to the last one, and nothing is doubled. Values are handled as UTF-8; bytes() turns the whole file.
 */
final class NeodesText
{
    private const array PLAIN = [
        '’' => "'", '‘' => "'", '‚' => "'", '′' => "'", '“' => '"', '”' => '"', '„' => '"',
        'œ' => 'oe', 'Œ' => 'OE', 'æ' => 'ae', 'Æ' => 'AE', 'ß' => 'ss', 'ø' => 'o', 'Ø' => 'O', 'ð' => 'd', 'Ð' => 'D', 'þ' => 'th', 'Þ' => 'Th',
        '–' => '-', '—' => '-', '‑' => '-', '‐' => '-', '−' => '-', '…' => '...', '€' => ' EUR ', '×' => 'x', '÷' => '/',
        '[' => '(', '{' => '(', ']' => ')', '}' => ')', ';' => ',', '%' => ' pour cent ',
        "\u{A0}" => ' ', "\u{202F}" => ' ', "\u{2009}" => ' ',
    ];

    /** The letters of the norm beyond ASCII, for a character class. */
    private const string LETTERS = 'A-Za-zÀ-ÅÇ-ÏÑ-ÖÙ-Ýà-åç-ïñ-öù-ýÿ';

    /** Free text: a job title, a company's name. No character more than twice in a row, but for a figure and for the « i » of « III » (the norm on a job title). */
    public static function free(string $value, int $length): string
    {
        $text = preg_replace('/[^ -~À-ÿ°«»]|[!#$<>?\\\\^`|~]/u', ' ', self::plain($value)) ?? '';

        return self::cut(preg_replace(['/([^0-9iI])\1{2,}/u', '/^[^'.self::LETTERS.'0-9]+/u'], ['$1$1', ''], $text) ?? '', $length);
    }

    /** A person's name: letters, spaces, hyphens and apostrophes, neither doubled nor at an end that refuses them. */
    public static function name(string $value, int $length): string
    {
        $text = preg_replace(['/[^'.self::LETTERS.' \'-]/u', '/ *- */u', '/([\'-])\1+/u'], [' ', '-', '$1'], self::plain($value)) ?? '';

        return trim(self::cut(ltrim($text, ' -'), $length), " -'");
    }

    /** A line of an address, or a place of birth: letters, digits, spaces, apostrophes, hyphens and points. */
    public static function address(string $value, int $length): string
    {
        $text = preg_replace(['/[^'.self::LETTERS.'0-9 \'.-]/u', '/([\'.-])\1+/u'], [' ', '$1'], self::plain($value)) ?? '';

        return trim(self::cut(ltrim($text, " .-'"), $length), " .-'");
    }

    /** A town of an address: unaccented letters, digits and spaces, without the « Cedex ». */
    public static function town(string $value, int $length): string
    {
        return self::cut(preg_replace(['/[^A-Za-z0-9]+/', '/ +cedex\b.*$/i'], [' ', ''], self::unaccented($value)) ?? '', $length);
    }

    /** A reference: letters without accents, digits and hyphens, no space. */
    public static function reference(string $value, int $length): string
    {
        return trim(substr(preg_replace('/[^A-Za-z0-9-]+/', '', self::unaccented($value)) ?? '', 0, $length), '-');
    }

    /** The bytes of a file of the norm. */
    public static function bytes(string $text): string
    {
        return mb_convert_encoding($text, 'ISO-8859-1', 'UTF-8');
    }

    private static function plain(string $value): string
    {
        $composed = \Normalizer::normalize($value, \Normalizer::FORM_C);
        $text = strtr(false === $composed ? $value : $composed, self::PLAIN);

        // A letter of another alphabet or beyond the encoding: its nearest unaccented one.
        return preg_replace_callback('/[^\x{00}-\x{FF}]/u', static fn (array $found): string => transliterator_transliterate('Any-Latin; Latin-ASCII', $found[0]) ?: ' ', $text) ?? '';
    }

    private static function unaccented(string $value): string
    {
        $split = \Normalizer::normalize(self::plain($value), \Normalizer::FORM_D);

        return preg_replace('/\p{Mn}+/u', '', false === $split ? $value : $split) ?? '';
    }

    private static function cut(string $text, int $length): string
    {
        return trim(mb_substr(trim(preg_replace('/ +/', ' ', $text) ?? ''), 0, $length));
    }
}
