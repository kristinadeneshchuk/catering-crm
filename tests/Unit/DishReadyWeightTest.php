<?php

namespace Tests\Unit;

use App\Models\Dish;
use PHPUnit\Framework\TestCase;

class DishReadyWeightTest extends TestCase
{
    public function test_ready_weight_scales_with_portion(): void
    {
        $dish = new Dish(['base_weight_g' => 495, 'ready_weight_g' => 560]);

        $this->assertSame(560, $dish->readyWeightFor(495));
        $this->assertSame(385, $dish->readyWeightFor(340));
    }

    public function test_ready_weight_is_null_when_not_weighed(): void
    {
        $this->assertNull((new Dish(['base_weight_g' => 495]))->readyWeightFor(340));
        $this->assertNull((new Dish(['ready_weight_g' => 300]))->readyWeightFor(340));
        $this->assertNull((new Dish(['base_weight_g' => 495, 'ready_weight_g' => 560]))->readyWeightFor(0));
    }
}
