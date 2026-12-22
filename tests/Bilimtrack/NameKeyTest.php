<?php

namespace App\Tests\Bilimtrack;

use App\Service\Bilimtrack\NameKey;
use PHPUnit\Framework\TestCase;

/**
 * The people are invented; the ways their names differ are the real ones.
 */
class NameKeyTest extends TestCase
{
    /**
     * @dataProvider samePerson
     */
    public function testSamePersonIsRecognised(string $last, string $first, string $otherLast, string $otherFirst): void
    {
        self::assertTrue(NameKey::similar($last, $first, $otherLast, $otherFirst));
        self::assertTrue(NameKey::similar($otherLast, $otherFirst, $last, $first), 'the other way round');
    }

    /**
     * @return iterable<string, array{string, string, string, string}>
     */
    public static function samePerson(): iterable
    {
        yield 'case, ё and Kyrgyz letters' => ['ӨМҮРОВА', 'Ёлка', 'омурова', 'елка'];
        yield 'decomposed й and ё' => ["Зеи\u{306}налов", 'Темир', 'Зейналов', 'Темир'];
        yield 'whole name in Latin' => ['Жумашев', 'Кыдыр', 'Zhumashev', 'Kydyr'];
        yield 'Latin digraphs' => ['Хошчуюлов', 'Яша', 'Khoshchuyulov', 'Yasha'];
        yield 'Latin oo, J and ya' => ['Жоошбаева', 'Асия', 'Jooshbaeva', 'Asiya'];
        yield 'Дж and Ж' => ['Джолдошов', 'Нур', 'Жолдошов', 'Нур'];
        yield 'letters swapped in the first name' => ['Сейтмуратов', 'Тоткосун', 'Сейтмуратов', 'Токтосун'];
        yield 'initials' => ['Сейтмуратов', 'Токтосун', 'Сейтмуратов', 'Т.К.'];
        yield 'initials next to the surname' => ['Сейтмуратов', 'Токтосун', 'Сейтмуратов Т.К.', ''];
        yield 'doubled consonant and another first name ending' => ['Исаматова', 'Гулзина', 'Иссаматова', 'Гулзинат'];
        yield 'shortened first name' => ['Калматова', 'Айгерим', 'Калматова', 'Ая'];
        yield 'no soft sign at the end' => ['Коваль', 'Нина', 'Ковал', 'Нина'];
        yield 'no soft sign in the middle' => ['Мельников', 'Олег', 'Мелников', 'Олег'];
        yield 'о for а near the end' => ['Сыдыканов', 'Эрлан', 'Сыдыконов', 'Эрлан'];
        yield 'inserted vowel' => ['Осмналиев', 'Эрлан', 'Осмоналиев', 'Эрлан'];
        yield 'letters swapped in the surname' => ['Сейтмуратов', 'Эрлан', 'Сейтумратов', 'Эрлан'];
        yield 'first name put first' => ['Калматова', 'Айгерим', 'Айгерим', 'Калматова'];
        yield 'everything in one field' => ['Калматова', 'Айгерим', 'Айгерим Калматова', ''];
        yield 'hyphen and space' => ['Калматова-Ким', 'Анна', 'Калматова Ким', 'Анна'];
        yield 'hyphen and nothing' => ['Абдул-Керимов', 'Нур', 'Абдулкеримов', 'Нур'];
        yield 'one half of a double surname' => ['Калматова-Ким', 'Анна', 'Калматова', 'Анна'];
        yield 'кызы' => ['Мелис кызы', 'Жаркын', 'Мелис', 'Жаркын'];
        yield 'уулу in Latin' => ['Мелис уулу', 'Нур', 'Melis uulu', 'Nur'];
        yield 'кызы written together' => ['Мелискызы', 'Жаркын', 'Мелис кызы', 'Жаркын'];
        yield 'ye after a consonant' => ['Салиев', 'Нур', 'Salyev', 'Nur'];
        yield 'yi before e' => ['Салиев', 'Нур', 'Salyiev', 'Nur'];
        yield 'iye' => ['Салиев', 'Нур', 'Saliyev', 'Nur'];
        yield 'ye in a five-letter surname' => ['Омиев', 'Нур', 'Omyev', 'Nur'];
        yield 'ye after a vowel' => ['Кумаев', 'Нур', 'Kumayev', 'Nur'];
        yield 'ye for ье' => ['Савельева', 'Анна', 'Savelyeva', 'Anna'];
        yield 'yo after a consonant' => ['Зёмов', 'Нур', 'Zyomov', 'Nur'];
        yield 'yo for ьё' => ['Муравьёв', 'Нур', 'Muravyov', 'Nur'];
        yield 'yo at the beginning' => ['Йолов', 'Нур', 'Yolov', 'Nur'];
        yield 'one letter apart in a five-letter surname' => ['Омиев', 'Нур', 'Умиев', 'Нур'];
        yield 'the surname alone' => ['Калматова', 'Айгерим', 'Калматова', 'Бегимай'];
    }

    /**
     * @dataProvider differentPeople
     */
    public function testDifferentPeopleAreNotConfused(string $last, string $first, string $otherLast, string $otherFirst): void
    {
        self::assertFalse(NameKey::similar($last, $first, $otherLast, $otherFirst));
        self::assertFalse(NameKey::similar($otherLast, $otherFirst, $last, $first), 'the other way round');
    }

    /**
     * @return iterable<string, array{string, string, string, string}>
     */
    public static function differentPeople(): iterable
    {
        yield 'only the first name is the same' => ['Калматова', 'Айгерим', 'Сейтмуратова', 'Айгерим'];
        yield 'only the initials are the same' => ['Калматова', 'А.', 'Сейтмуратова', 'А.'];
        yield 'only кызы is the same' => ['Мелис кызы', 'Жаркын', 'Токто кызы', 'Бегимай'];
        yield 'short surnames one letter apart' => ['Ким', 'Анна', 'Кан', 'Пётр'];
        yield 'no name at all' => ['', '', '', ''];
        yield 'nothing to compare with' => ['Калматова', 'Айгерим', '', ''];
    }

    public function testAllRequestsAreComparedWithAllAccountsQuickly(): void
    {
        $started = microtime(true);
        for ($request = 0; $request < 10; ++$request) {
            for ($account = 0; $account < 1000; ++$account) {
                NameKey::similar('Калматова'.str_repeat('ж', $request % 2).'-Ким', 'Айгерим', 'Сейтмуратов '.self::letters($account), 'Токтосун');
            }
        }

        self::assertLessThan(3.0, microtime(true) - $started);
    }

    private static function letters(int $number): string
    {
        return strtr((string) $number, ['а', 'б', 'в', 'г', 'д', 'е', 'ж', 'з', 'и', 'к']);
    }
}
