<?php

namespace App\Service\Bilimtrack;

/**
 * Reduces a name to what people type the same way: case, spacing and the
 * letters that are often replaced on a Russian keyboard do not matter.
 */
final class NameKey
{
    private const LETTERS = ['ё' => 'е', 'ө' => 'о', 'ү' => 'у', 'ң' => 'н'];

    public static function of(string $last, string $first): string
    {
        $name = strtr(mb_strtolower($last.' '.$first), self::LETTERS);

        return trim((string) preg_replace('/\s+/u', ' ', $name));
    }
}
