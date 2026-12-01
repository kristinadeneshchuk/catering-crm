<?php

namespace Tests\Unit;

use App\Support\KitchenStopNote;
use PHPUnit\Framework\TestCase;

class KitchenStopNoteTest extends TestCase
{
    private const KOVALOVA = 'ЧАСНИКОВИЙ СОУС НЕ КЛАСТИ, креветки без соусу (не сподобався клієнтці 29.11); м\'ясо, рибу й креветки зважити й покласти окремим контейнером; без горошку, кукурудзи, квасолі, батата';

    public function test_ban_is_separated_from_packing_and_from_general_restrictions(): void
    {
        $this->assertSame(
            'ЧАСНИКОВИЙ СОУС НЕ КЛАСТИ, креветки без соусу (не сподобався клієнтці 29.11)',
            KitchenStopNote::text(self::KOVALOVA),
        );
        $this->assertSame('БЕЗ ЛАВАША: курку подати боулом', KitchenStopNote::text('БЕЗ ЛАВАША: курку подати боулом; без солодкого, без хліба'));
        $this->assertNull(KitchenStopNote::text('білкова добавка, окремий контейнер'));
        $this->assertNull(KitchenStopNote::text('без горошку, кукурудзи, кінзи, каррі'));
        $this->assertNull(KitchenStopNote::text('індичка (філе) → Лосось з/м'));
    }

    public function test_banned_product_is_found_and_others_are_not(): void
    {
        $w = KitchenStopNote::words(self::KOVALOVA);

        $this->assertTrue(KitchenStopNote::hits('часник', $w));
        foreach (['креветки', 'картопля', 'молоко', 'масло вершкове', 'Помідор', 'олія оливкова', 'горошок зелений'] as $keep) {
            $this->assertFalse(KitchenStopNote::hits($keep, $w), $keep);
        }
    }

    public function test_generic_first_word_needs_second_word(): void
    {
        $w = KitchenStopNote::words('соус унагі не класти; кето: без круп, без солодких соусів');
        $this->assertFalse(KitchenStopNote::hits('Соус песто н\\ф', $w));
        $this->assertFalse(KitchenStopNote::hits('соус соєвий', $w));

        $w = KitchenStopNote::words('зелену цибулю не класти; без свіжої цибулі');
        $this->assertTrue(KitchenStopNote::hits('цибуля зелена свіжа', $w));
        $this->assertFalse(KitchenStopNote::hits('цибуля ріпчаста', $w));

        $this->assertTrue(KitchenStopNote::hits('Бальзамик крем', KitchenStopNote::words('бальзамік-крем не класти')));
        $this->assertTrue(KitchenStopNote::hits('[НФ] Лосось с/с н/ф', KitchenStopNote::words('лосось не класти; без риби, без курячого стегна')));
        $this->assertFalse(KitchenStopNote::hits('Куряче філе запечене н/ф', KitchenStopNote::words('лосось не класти; без риби, без курячого стегна')));
    }

    public function test_packing_phrase_with_verb_in_the_middle_does_not_ban_product(): void
    {
        $w = KitchenStopNote::words('креветки не класти в один контейнер з рисом');
        $this->assertFalse(KitchenStopNote::hits('креветки', $w));
        $this->assertNotNull(KitchenStopNote::text('креветки не класти в один контейнер з рисом'));
    }

    public function test_explicit_bez_with_colon(): void
    {
        $this->assertTrue(KitchenStopNote::hits('цибуля ріпчаста', KitchenStopNote::words('без: цибуля ріпчаста, часник')));
        $this->assertTrue(KitchenStopNote::hits('часник', KitchenStopNote::words('без: цибуля ріпчаста, часник')));
        $this->assertTrue(KitchenStopNote::hits('цибуля ріпчаста', KitchenStopNote::words('без: цибуля')));
        $this->assertTrue(KitchenStopNote::hits('часник', KitchenStopNote::words('не класти часник')));
    }
}
