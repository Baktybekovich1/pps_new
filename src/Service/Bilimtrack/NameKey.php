<?php

namespace App\Service\Bilimtrack;

/**
 * Compares names the way they get typed: in Latin, without a soft sign, with
 * a letter doubled, lost or swapped.
 *
 * Deliberately loose. A needless match costs a super admin one look, a missed
 * one gives the person an empty account and hides their awards.
 */
final class NameKey
{
    /** Applied to lower-case text without diacritics; the longest key wins. */
    private const LETTERS = [
        // Kyrgyz letters and the ones that are easily mixed up.
        'ө' => 'о', 'ү' => 'у', 'ң' => 'н', 'ы' => 'и', 'э' => 'е', 'щ' => 'ш', 'дж' => 'ж',
        'я' => 'иа', 'ю' => 'иу', 'ь' => '', 'ъ' => '', "'" => '', '’' => '', 'ʼ' => '', '`' => '',
        // Latin.
        'shch' => 'ш', 'dzh' => 'ж', 'zh' => 'ж', 'kh' => 'х', 'ch' => 'ч', 'sh' => 'ш', 'ts' => 'ц',
        'yo' => 'е', 'ye' => 'е', 'ck' => 'к', 'ph' => 'ф', 'dj' => 'ж',
        'a' => 'а', 'b' => 'б', 'c' => 'к', 'd' => 'д', 'e' => 'е', 'f' => 'ф', 'g' => 'г', 'h' => 'х',
        'i' => 'и', 'ı' => 'и', 'j' => 'ж', 'k' => 'к', 'l' => 'л', 'm' => 'м', 'n' => 'н', 'o' => 'о',
        'p' => 'п', 'q' => 'к', 'r' => 'р', 's' => 'с', 't' => 'т', 'u' => 'у', 'v' => 'в', 'w' => 'в',
        'x' => 'кс', 'y' => 'и', 'z' => 'з',
    ];

    /** Shorter surnames differ by a letter too often to mean the same person. */
    private const MIN_LENGTH_FOR_TYPOS = 5;

    /** @var array<string, string[]> words() of the fields seen so far: every request is compared with every account */
    private static array $words = [];

    /**
     * Whether it may be the same person: a surname of one is found in the name
     * of the other. First names do not have to agree, since they are the part
     * that gets shortened, replaced with initials and misspelled.
     */
    public static function similar(string $last, string $first, string $otherLast, string $otherFirst): bool
    {
        $surnames = self::words($last);
        $otherSurnames = self::words($otherLast);

        return self::anyAlike($surnames, [...$otherSurnames, ...self::words($otherFirst)])
            || self::anyAlike($otherSurnames, [...$surnames, ...self::words($first)]);
    }

    /**
     * The name with everything that does not tell people apart removed.
     */
    public static function of(string $last, string $first = ''): string
    {
        // Decomposed, й and ё are и and е with a mark, whichever way they were typed.
        $name = \Normalizer::normalize(mb_strtolower($last.' '.$first), \Normalizer::FORM_D);
        $name = strtr((string) preg_replace('/\p{Mn}+/u', '', (string) $name), self::LETTERS);

        return trim((string) preg_replace(
            ['/[^\p{L}]+/u', '/(\p{L})\1+/u', '/(?:кизи|улу)(?= |$)/u', '/ +/'],
            [' ', '$1', '', ' '],
            $name
        ));
    }

    /**
     * The words of one field, and all of them together: a double name is
     * written both ways. Initials say nothing.
     *
     * "ye" and "yo" stand for е and ё as well as for ие and ио (Салиев is both
     * Salyev and Saliyev), so each word is also there with those reduced to е.
     *
     * @return string[]
     */
    private static function words(string $field): array
    {
        if (isset(self::$words[$field])) {
            return self::$words[$field];
        }

        $words = explode(' ', self::of($field));
        if (count($words) > 1) {
            $words[] = implode('', $words);
        }
        $words = array_unique([...$words, ...str_replace(['ие', 'ио'], 'е', $words)]);

        return self::$words[$field] = array_filter($words, static fn (string $word) => mb_strlen($word) > 1);
    }

    /**
     * @param string[] $surnames
     * @param string[] $words
     */
    private static function anyAlike(array $surnames, array $words): bool
    {
        foreach ($surnames as $surname) {
            foreach ($words as $word) {
                if ($surname === $word || self::differByOneTypo($surname, $word)) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * One letter replaced, added or lost, or two neighbours swapped.
     */
    private static function differByOneTypo(string $a, string $b): bool
    {
        $lengths = [mb_strlen($a), mb_strlen($b)];
        if (min($lengths) < self::MIN_LENGTH_FOR_TYPOS || abs($lengths[0] - $lengths[1]) > 1) {
            return false;
        }
        $a = mb_str_split($a);
        $b = mb_str_split($b);

        // Only what is left between the common beginning and the common end differs.
        while ([] !== $a && [] !== $b && $a[0] === $b[0]) {
            array_shift($a);
            array_shift($b);
        }
        while ([] !== $a && [] !== $b && end($a) === end($b)) {
            array_pop($a);
            array_pop($b);
        }

        return (count($a) <= 1 && count($b) <= 1) || (2 === count($a) && $a === array_reverse($b));
    }
}
