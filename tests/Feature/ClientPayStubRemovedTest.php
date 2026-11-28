<?php

namespace Tests\Feature;

use App\Models\Client;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * Колишня заглушка «Оплатити» в кабінеті клієнта ставила замовленню status=active
 * без жодної оплати. Маршрут прибрано — POST не має активувати замовлення.
 */
class ClientPayStubRemovedTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Schema::create('orders', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('client_id'); $t->string('status'); $t->timestamps();
        });
        DB::table('orders')->insert(['id' => 1, 'client_id' => 1, 'status' => 'new']);
    }

    public function test_pay_route_is_not_registered(): void
    {
        $this->assertFalse(Route::has('client.order.pay'));
    }

    public function test_post_pay_does_not_activate_order(): void
    {
        $client = (new Client)->forceFill(['id' => 1]);
        $client->exists = true;

        $this->actingAs($client, 'client')
            ->withoutMiddleware(\Illuminate\Foundation\Http\Middleware\VerifyCsrfToken::class)
            ->post('/client/order/1/pay')
            ->assertNotFound();

        $this->assertSame('new', DB::table('orders')->where('id', 1)->value('status'));
    }
}
