<?php

namespace Tests\Feature;

use App\Models\Order;
use App\Models\OrderDay;
use Illuminate\Support\Carbon;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Support\BuildsInboxTestSchema;
use Tests\TestCase;

/**
 * Прості зміни замовлення з Inbox (POST /orders/{order}/changes): перенос дня,
 * адреса й час на окремі дні. Головне: сума й кількість днів не змінюються,
 * день «у роботі» не чіпаємо, paused і індивідуальні меню лишаються менеджеру.
 */
class InboxOrderChangeTest extends TestCase
{
    use BuildsInboxTestSchema;

    protected function setUp(): void
    {
        parent::setUp();

        config()->set('services.inbox.token', 'test-service-token');
        $this->buildInboxSchema();

        // Закриті слоти доставки (сб вечір, нд ранок) ScheduleService читає з settings; порожня таблиця = типові.
        if (! Schema::hasTable('settings')) {
            Schema::create('settings', function (Blueprint $t) {
                $t->id();
                $t->string('key')->unique();
                $t->text('value')->nullable();
                $t->timestamps();
            });
        }

        // Середа, 10:00 — до дедлайну кухні.
        Carbon::setTestNow(Carbon::parse('2026-12-09 10:00:00', config('app.timezone')));
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /** Замовлення на будні 10–16.12 (5 днів), ранкова доставка. */
    private function makeOrder(array $extra = []): Order
    {
        $ids      = $this->seedCatalog(pricePerDay: 900);
        $clientId = $this->makeClient();

        $id = $this->postJson('/api/inbox/v1/orders', array_merge([
            'project_id'    => $ids['project_id'],
            'client_id'     => $clientId,
            'tariff_id'     => $ids['tariff_id'],
            'calories'      => 1600,
            'days'          => 5,
            'start_date'    => '2026-12-10',
            'delivery_days' => ['2026-12-10', '2026-12-11', '2026-12-14', '2026-12-15', '2026-12-16'],
        ], $extra), $this->authHeaders())->assertCreated()->json('order.id');

        return Order::findOrFail($id);
    }

    private function change(Order $order, array $body)
    {
        return $this->postJson("/api/inbox/v1/orders/{$order->id}/changes", $body, $this->authHeaders());
    }

    private function days(Order $order): array
    {
        return OrderDay::where('order_id', $order->id)->orderBy('date')->pluck('date')
            ->map(fn ($d) => Carbon::parse($d)->toDateString())->all();
    }

    public function test_it_requires_the_service_token(): void
    {
        $order = $this->makeOrder();

        $this->postJson("/api/inbox/v1/orders/{$order->id}/changes", ['action' => 'move_day'])->assertStatus(401);
    }

    public function test_dry_run_says_what_would_happen_and_changes_nothing(): void
    {
        $order = $this->makeOrder();

        $this->change($order, ['action' => 'move_day', 'from' => '2026-12-14', 'to' => '2026-12-17', 'dry_run' => true])
            ->assertOk()
            ->assertJsonPath('applied', false)
            ->assertJsonPath('to', '2026-12-17');

        $this->assertSame(['2026-12-10', '2026-12-11', '2026-12-14', '2026-12-15', '2026-12-16'], $this->days($order));
    }

    public function test_it_moves_a_day_and_keeps_days_count_and_price(): void
    {
        $order  = $this->makeOrder();
        $before = $order->only(['duration', 'total_price', 'final_price']);

        $this->change($order, ['action' => 'move_day', 'from' => '2026-12-14', 'to' => '2026-12-17'])
            ->assertOk()
            ->assertJsonPath('applied', true)
            ->assertJsonPath('order.end_date', '2026-12-17');

        $this->assertSame(['2026-12-10', '2026-12-11', '2026-12-15', '2026-12-16', '2026-12-17'], $this->days($order));

        $order->refresh();
        $this->assertSame($before, $order->only(['duration', 'total_price', 'final_price']));
        $this->assertSame('2026-12-17', Carbon::parse($order->end_date)->toDateString());
        $this->assertSame(1, DB::table('activity_log')->where('description', 'like', 'Inbox: день 14.12 перенесено на 17.12')->count());
    }

    public function test_a_skipped_day_goes_to_the_end_keeping_the_weekday_rhythm(): void
    {
        $order = $this->makeOrder();

        // Замовлення без вихідних: 16.12 — середа, наступний вільний будній — четвер 17.12.
        $this->change($order, ['action' => 'move_day', 'from' => '2026-12-11'])
            ->assertOk()
            ->assertJsonPath('to', '2026-12-17');

        // Ще один пропуск: 17.12 зайнято → пʼятниця 18.12; далі вихідні перескакуємо.
        $this->change($order, ['action' => 'move_day', 'from' => '2026-12-14'])->assertOk()->assertJsonPath('to', '2026-12-18');
        $this->change($order, ['action' => 'move_day', 'from' => '2026-12-15'])->assertOk()->assertJsonPath('to', '2026-12-21');

        $this->assertCount(5, $this->days($order));
    }

    public function test_moving_the_first_day_updates_the_start_date(): void
    {
        $order = $this->makeOrder(['start_date' => '2026-12-11', 'delivery_days' => ['2026-12-11', '2026-12-14', '2026-12-15', '2026-12-16', '2026-12-17']]);

        $this->change($order, ['action' => 'move_day', 'from' => '2026-12-11'])->assertOk()->assertJsonPath('to', '2026-12-18');

        $order->refresh();
        $this->assertSame('2026-12-14', Carbon::parse($order->start_date)->toDateString());
        $this->assertSame('2026-12-18', Carbon::parse($order->end_date)->toDateString());
    }

    public function test_a_day_already_in_work_is_not_touched(): void
    {
        $order = $this->makeOrder();

        // Після 11:00 завтрашній день уже в роботі.
        Carbon::setTestNow(Carbon::parse('2026-12-09 11:05:00', config('app.timezone')));
        $this->change($order, ['action' => 'move_day', 'from' => '2026-12-10'])
            ->assertStatus(422)
            ->assertJsonPath('ok', false);
        $this->assertStringContainsString('після 11:00', $this->change($order, ['action' => 'move_day', 'from' => '2026-12-10'])->json('message'));

        // І перенести НА завтра після дедлайну теж не можна.
        $this->change($order, ['action' => 'move_day', 'from' => '2026-12-16', 'to' => '2026-12-10'])->assertStatus(422);

        // Сьогоднішній день — ніколи.
        Carbon::setTestNow(Carbon::parse('2026-12-10 07:00:00', config('app.timezone')));
        $this->assertStringContainsString('вже сьогодні', $this->change($order, ['action' => 'move_day', 'from' => '2026-12-10'])->assertStatus(422)->json('message'));

        // День уже в маршруті курʼєра або з ручним переносом доставки.
        OrderDay::where('order_id', $order->id)->whereDate('date', '2026-12-15')->update(['ant_route_id' => 'r-1']);
        $this->assertStringContainsString('маршруті', $this->change($order, ['action' => 'move_day', 'from' => '2026-12-15'])->assertStatus(422)->json('message'));
        OrderDay::where('order_id', $order->id)->whereDate('date', '2026-12-16')->update(['delivery_date_override' => '2026-12-15']);
        $this->change($order, ['action' => 'move_day', 'from' => '2026-12-16'])->assertStatus(422);

        $this->assertSame(['2026-12-10', '2026-12-11', '2026-12-14', '2026-12-15', '2026-12-16'], $this->days($order));
    }

    public function test_evening_delivery_counts_from_the_evening_before(): void
    {
        // Вечірня доставка: раціон на пʼятницю 11.12 везуть у четвер 10.12 ввечері.
        $order = $this->makeOrder(['delivery_window' => 'evening']);

        Carbon::setTestNow(Carbon::parse('2026-12-09 12:00:00', config('app.timezone')));
        // Доставка дня 11.12 — завтра (10.12), а вже після 11:00 → не можна.
        $this->change($order, ['action' => 'move_day', 'from' => '2026-12-11'])->assertStatus(422);
        // День 14.12 везуть у неділю ввечері — ще можна.
        $this->change($order, ['action' => 'move_day', 'from' => '2026-12-14'])->assertOk();
    }

    public function test_it_refuses_impossible_moves(): void
    {
        $order = $this->makeOrder();

        $this->change($order, ['action' => 'move_day', 'from' => '2026-12-12'])->assertStatus(422);                         // такого дня немає
        $this->change($order, ['action' => 'move_day', 'from' => '2026-12-14', 'to' => '2026-12-15'])->assertStatus(422);    // дата зайнята
        $this->change($order, ['action' => 'move_day', 'from' => '2026-12-14', 'to' => '2026-12-14'])->assertStatus(422);    // та сама
        $this->change($order, ['action' => 'move_day', 'from' => '2026-12-14', 'to' => '2027-03-01'])->assertStatus(422);    // надто далеко
        $this->change($order, ['action' => 'move_day'])->assertStatus(422);                                                  // не сказано який
        $this->change($order, ['action' => 'drop_day', 'from' => '2026-12-14'])->assertStatus(422);                          // невідома дія
    }

    public function test_paused_finished_and_individual_orders_are_left_to_the_manager(): void
    {
        $order = $this->makeOrder();

        // paused — sticky: не редагуємо і статус не чіпаємо.
        DB::table('orders')->where('id', $order->id)->update(['status' => 'paused']);
        $this->assertStringContainsString('не активне', $this->change($order, ['action' => 'move_day', 'from' => '2026-12-14'])->assertStatus(422)->json('message'));
        $this->assertSame('paused', DB::table('orders')->where('id', $order->id)->value('status'));

        DB::table('orders')->where('id', $order->id)->update(['status' => 'finished']);
        $this->change($order, ['action' => 'day_time', 'delivery_time' => '06:00-08:00'])->assertStatus(422);

        DB::table('orders')->where('id', $order->id)->update(['status' => 'active', 'menu_type' => 'individual']);
        $this->assertStringContainsString('індивідуальне меню', $this->change($order, ['action' => 'move_day', 'from' => '2026-12-14'])->assertStatus(422)->json('message'));
    }

    public function test_the_status_stays_as_it_was_after_a_move(): void
    {
        $order  = $this->makeOrder();
        $status = $order->status;

        $this->change($order, ['action' => 'move_day', 'from' => '2026-12-16'])->assertOk();

        $this->assertSame($status, $order->refresh()->status);
    }

    public function test_it_sets_an_address_for_named_days_only(): void
    {
        $order = $this->makeOrder(['address' => ['address' => 'Київ, вул. Стара, 1', 'apartment' => '5']]);

        $this->change($order, [
            'action'  => 'day_address',
            'dates'   => ['2026-12-15', '2026-12-16'],
            'address' => ['address' => 'Київ, вул. Нова, 7', 'entrance' => '2', 'intercom' => '45'],
        ])->assertOk()->assertJsonPath('days', ['2026-12-15', '2026-12-16']);

        $moved = OrderDay::where('order_id', $order->id)->whereDate('date', '2026-12-15')->first();
        $this->assertSame('Київ, вул. Нова, 7', $moved->address);
        $this->assertSame('2', $moved->address_entrance);
        $this->assertNull($moved->address_apartment, 'стара квартира не тягнеться за новою адресою');
        $this->assertStringContainsString('Домофон: 45', $moved->delivery_comment);

        $kept = OrderDay::where('order_id', $order->id)->whereDate('date', '2026-12-14')->first();
        $this->assertSame('Київ, вул. Стара, 1', $kept->address);
    }

    public function test_an_address_without_dates_covers_only_days_not_yet_in_work(): void
    {
        $order = $this->makeOrder();

        Carbon::setTestNow(Carbon::parse('2026-12-09 12:00:00', config('app.timezone')));

        $this->change($order, ['action' => 'day_address', 'address' => ['address' => 'Київ, вул. Нова, 7']])
            ->assertOk()
            ->assertJsonPath('days', ['2026-12-11', '2026-12-14', '2026-12-15', '2026-12-16']);

        $this->assertNull(OrderDay::where('order_id', $order->id)->whereDate('date', '2026-12-10')->value('address'));

        $this->change($order, ['action' => 'day_address', 'dates' => ['2026-12-10'], 'address' => ['address' => 'Київ, вул. Нова, 7']])->assertStatus(422);
        $this->change($order, ['action' => 'day_address', 'dates' => ['2026-12-15']])->assertStatus(422);
    }

    public function test_it_changes_the_time_slot_within_the_same_window_only(): void
    {
        $order = $this->makeOrder();

        $this->change($order, ['action' => 'day_time', 'dates' => ['2026-12-14'], 'delivery_time' => '06:00-08:00'])->assertOk();
        $this->assertSame('06:00-08:00', OrderDay::where('order_id', $order->id)->whereDate('date', '2026-12-14')->value('delivery_time'));
        $this->assertNull(OrderDay::where('order_id', $order->id)->whereDate('date', '2026-12-15')->value('delivery_time'));

        // Вечірній проміжок для ранкового замовлення — це зміна вікна, її робить менеджер.
        $this->assertStringContainsString('зміну вікна робить менеджер',
            $this->change($order, ['action' => 'day_time', 'dates' => ['2026-12-15'], 'delivery_time' => '18:00-22:00'])->assertStatus(422)->json('message'));
    }
}
