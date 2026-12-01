<?php

namespace App\Support;

/**
 * Заборони з примітки до страви в персональному меню: «ЧАСНИКОВИЙ СОУС НЕ КЛАСТИ»,
 * «без: цибуля», «без горошку, кукурудзи».
 *
 * 30.11 кухня зварила страву за назвою («…в часниковому соусі») і поклала соус
 * клієнтці, якій його заборонили: заборона стояла зеленим рядком унизу картки
 * поруч із пакувальними примітками, а в клітинці часнику були звичайні грами.
 * Тому заборону відділяємо від пакування (друкується червоним угорі картки),
 * а продукт, названий у ній, отримує «НЕ класти» замість грамів.
 */
class KitchenStopNote
{
    private const VERB = 'не\s+(?:класти|кладемо|додавати|додаємо|давати|лити|поливати|заправляти)';

    /** Частини примітки (через «;»), які є забороною, а не пакуванням. */
    public static function clauses(?string $note): array
    {
        return array_values(array_filter(
            array_map('trim', explode(';', (string) $note)),
            fn ($p) => $p !== '' && ! str_contains($p, '→') && self::isStop($p),
        ));
    }

    /**
     * Заборона саме до цієї страви: «… не класти», «без: продукт» або «БЕЗ …» великими.
     * Загальні обмеження клієнта («без горошку, кукурудзи; без цукру») сюди не йдуть:
     * вони є майже в кожній примітці, і червона плашка на кожній картці перестала б читатись.
     */
    public static function isStop(string $part): bool
    {
        return preg_match('/(?<!\p{L})'.self::VERB.'(?!\p{L})/iu', $part)
            || preg_match('/^без:/iu', $part)
            || preg_match('/^БЕЗ\s+\p{Lu}{2}/u', $part);
    }

    /** Текст заборони одним рядком — для червоної плашки й наліпки. */
    public static function text(?string $note): ?string
    {
        $c = self::clauses($note);

        return $c ? implode('; ', $c) : null;
    }

    /**
     * Слова, що називають заборонений продукт. Беремо лише однозначні форми:
     * «X не класти», «не класти X», «без: X, Y». Фразу, де дієслово стоїть
     * посередині («креветки не класти в один контейнер з рисом»), не чіпаємо —
     * це пакування, а не заборона продукту; вона лишається тільки в плашці.
     *
     * @return list<list<string>> по забороні — слова в нижньому регістрі
     */
    public static function words(?string $note): array
    {
        $out = [];
        foreach (self::clauses($note) as $clause) {
            $clause = preg_replace('/\([^)]*\)/u', ' ', $clause);
            if (preg_match('/^без:\s*(.+)$/iu', $clause, $m)) {
                foreach (explode(',', $m[1]) as $item) {
                    if ($w = self::split($item)) $out[] = $w;
                }

                continue;
            }
            foreach (array_map('trim', explode(',', $clause)) as $seg) {
                if (! preg_match('/^(.*?)(?<!\p{L})'.self::VERB.'(?!\p{L})(.*)$/iu', $seg, $m)) {
                    continue;
                }
                $before = trim($m[1]);
                $after  = trim($m[2]);
                if (($before !== '' xor $after !== '') && ($w = self::split($before.$after))) {
                    $out[] = $w;
                }
            }
        }

        return $out;
    }

    /** Перше слово назви, яке саме по собі продукт не називає: «соус песто», «куряче філе». */
    private const GENERIC = ['соус', 'філе', 'куряче', 'куряча', 'курячий', 'сир', 'крем', 'каша', 'салат', 'суп',
        'перець', 'цибуля', 'масло', 'олія', 'хліб', 'мікрогрін', 'мікс', 'суміш', 'сік', 'рис'];

    /**
     * Чи названо цей продукт (рядок техкарти) у забороні. Збіг за першим словом назви;
     * якщо воно загальне («соус», «цибуля») — має збігтись і друге: «соус унагі не класти»
     * не знімає «соус песто», «зелену цибулю не класти» не знімає ріпчасту.
     */
    public static function hits(string $rowName, array $bans): bool
    {
        $name = self::split(preg_replace('/^\[НФ\]\s*/u', '', $rowName), 4);
        if (! $name) {
            return false;
        }
        $generic = in_array($name[0], self::GENERIC, true);
        foreach ($bans as $words) {
            if (! self::stemIn($name[0], $words)) {
                continue;
            }
            // Загальне слово: або заборонено саме його («соус не класти»), або збіглось і уточнення.
            if (! $generic || count($words) === 1 || (isset($name[1]) && self::stemIn($name[1], $words))) {
                return true;
            }
        }

        return false;
    }

    /** Основа без закінчення: «часник» → «часни» (ловить «часниковий»), «молоко» → «молок» (не «молотий»). */
    private static function stemIn(string $word, array $words): bool
    {
        $len = mb_strlen($word);
        $stem = mb_substr($word, 0, $len >= 6 ? max(5, $len - 2) : max(4, $len - 1));
        foreach ($words as $w) {
            if (str_starts_with($w, $stem)) {
                return true;
            }
        }

        return false;
    }

    private static function split(string $text, int $minLen = 3): array
    {
        return array_values(array_filter(
            preg_split('/[^\p{L}\']+/u', mb_strtolower($text)) ?: [],
            fn ($w) => mb_strlen($w) >= $minLen && ! in_array($w, ['без', 'або', 'але', 'для', 'при'], true),
        ));
    }
}
