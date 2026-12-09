<?php

namespace Tests\Feature;

use App\Models\ClientAddress;
use App\Models\Order;
use App\Models\OrderDay;
use Carbon\Carbon;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Tests\Support\BuildsInboxTestSchema;
use Tests\TestCase;

/**
 * Адреса з Inbox має стати збереженою адресою клієнта: маршрут шукає точку за точним текстом адреси дня
 * серед збережених адрес, а не знайшовши — везе на основну (стару).
 */
class InboxSavedAddressTest extends TestCase
{
    use BuildsInboxTestSchema;

    private array $ids;

    protected function setUp(): void
    {
        parent::setUp();

        config()->set('services.inbox.token', 'test-service-token');
        config()->set('services.geocoder.enabled', false);
        $this->buildInboxSchema();

        if (! Schema::hasTable('settings')) {
            Schema::create('settings', function (Blueprint $t) {
                $t->id();
                $t->string('key')->unique();
                $t->text('value')->nullable();
                $t->timestamps();
            });
        }

        Carbon::setTestNow(Carbon::parse('2026-12-09 10:00:00', config('app.timezone')));
        $this->ids = $this->seedCatalog(pricePerDay: 900);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function order(int $clientId, array $address): Order
    {
        $id = $this->postJson('/api/inbox/v1/orders', [
            'project_id' => $this->ids['project_id'], 'client_id' => $clientId, 'tariff_id' => $this->ids['tariff_id'],
            'calories'   => 1600, 'days' => 2, 'start_date' => '2026-12-14', 'address' => $address,
        ], $this->authHeaders())->assertCreated()->json('order.id');

        return Order::findOrFail($id);
    }

    private function dayAddresses(Order $order): array
    {
        return OrderDay::where('order_id', $order->id)->pluck('address')->unique()->values()->all();
    }

    public function test_a_new_address_becomes_a_saved_address_and_the_old_default_stays(): void
    {
        $clientId = $this->makeClient();
        $old = ClientAddress::create(['client_id' => $clientId, 'address' => '1-А, Микільсько-Слобідська вулиця, Київ', 'is_default' => true, 'lat' => '50.45', 'lng' => '30.59']);

        $order = $this->order($clientId, ['address' => 'Оболонський проспект, 6-А', 'entrance' => '1', 'floor' => '15', 'apartment' => '68', 'handoff' => 'Залишати біля дверей, не дзвонити']);

        $new = ClientAddress::where('client_id', $clientId)->where('id', '!=', $old->id)->sole();
        $this->assertSame('Оболонський проспект, 6-А', $new->address);
        $this->assertSame('68', $new->address_apartment);
        $this->assertFalse($new->is_default, 'основну адресу при кількох адресах міняє менеджер');
        $this->assertTrue($old->fresh()->is_default);
        $this->assertStringContainsString('не дзвонити', (string) $new->delivery_comment);

        // Текст у днях — рівно як у збереженій адресі: саме за ним маршрут знаходить точку.
        $this->assertSame([$new->address], $this->dayAddresses($order));
    }

    public function test_an_address_already_saved_is_reused_with_its_exact_text(): void
    {
        $clientId = $this->makeClient();
        ClientAddress::create(['client_id' => $clientId, 'address' => '1-А, Микільсько-Слобідська вулиця, Київ', 'is_default' => true, 'lat' => '50.45', 'lng' => '30.59']);
        $saved = ClientAddress::create(['client_id' => $clientId, 'address' => ' Оболонський проспект 6А, Оболонь, Оболонський район, Київ, 02000, Україна', 'is_default' => false, 'lat' => '50.50', 'lng' => '30.49']);

        $order = $this->order($clientId, ['address' => 'Оболонський проспект, 6-А', 'apartment' => '68']);

        $this->assertSame(2, ClientAddress::where('client_id', $clientId)->count(), 'дубля не створюємо');
        $this->assertSame([$saved->address], $this->dayAddresses($order));
        $this->assertSame('68', OrderDay::where('order_id', $order->id)->value('address_apartment'));
    }

    public function test_another_house_on_the_same_street_is_a_different_address(): void
    {
        $clientId = $this->makeClient();
        ClientAddress::create(['client_id' => $clientId, 'address' => 'Оболонський проспект 6А, Київ', 'is_default' => true, 'lat' => '50.50', 'lng' => '30.49']);

        $order = $this->order($clientId, ['address' => 'Оболонський проспект, 16']);

        $this->assertSame(2, ClientAddress::where('client_id', $clientId)->count());
        $this->assertSame(['Оболонський проспект, 16'], $this->dayAddresses($order));
    }

    public function test_the_first_address_of_a_client_becomes_the_default(): void
    {
        $clientId = $this->makeClient();

        $this->order($clientId, ['address' => 'Київ, вул. Нова, 7', 'apartment' => '3']);

        $only = ClientAddress::where('client_id', $clientId)->sole();
        $this->assertTrue($only->is_default);
    }

    public function test_an_order_without_an_address_creates_nothing(): void
    {
        $clientId = $this->makeClient();

        $this->postJson('/api/inbox/v1/orders', [
            'project_id' => $this->ids['project_id'], 'client_id' => $clientId, 'tariff_id' => $this->ids['tariff_id'],
            'calories'   => 1600, 'days' => 2, 'start_date' => '2026-12-14',
        ], $this->authHeaders())->assertCreated();

        $this->assertSame(0, ClientAddress::where('client_id', $clientId)->count());
    }

    public function test_changing_the_address_of_days_saves_it_too_but_a_dry_run_does_not(): void
    {
        $clientId = $this->makeClient();
        ClientAddress::create(['client_id' => $clientId, 'address' => 'Київ, вул. Стара, 1', 'is_default' => true, 'lat' => '50.45', 'lng' => '30.59']);
        $order = $this->order($clientId, ['address' => 'Київ, вул. Стара, 1']);
        $body = ['action' => 'day_address', 'address' => ['address' => 'Київ, вул. Нова, 7', 'apartment' => '12']];

        $this->postJson("/api/inbox/v1/orders/{$order->id}/changes", $body + ['dry_run' => true], $this->authHeaders())->assertOk();
        $this->assertSame(1, ClientAddress::where('client_id', $clientId)->count(), 'перевірка нічого не зберігає');

        $this->postJson("/api/inbox/v1/orders/{$order->id}/changes", $body, $this->authHeaders())->assertOk();
        $new = ClientAddress::where('client_id', $clientId)->where('address', 'Київ, вул. Нова, 7')->sole();
        $this->assertFalse($new->is_default);
        $this->assertSame([$new->address], $this->dayAddresses($order));
    }

    public function test_cash_is_written_into_the_delivery_comment_of_the_saved_address(): void
    {
        $clientId = $this->makeClient();
        $saved = ClientAddress::create(['client_id' => $clientId, 'address' => 'Київ, вул. Стара, 1', 'is_default' => true, 'lat' => '50.45', 'lng' => '30.59',
            'delivery_comment' => 'Калітка з кодом 2019#, зустріне біля підʼїзду']);

        $body = ['project_id' => $this->ids['project_id'], 'client_id' => $clientId, 'tariff_id' => $this->ids['tariff_id'],
            'calories' => 1600, 'days' => 2, 'start_date' => '2026-12-14', 'payment_method' => 'cash'];

        // Без адреси в запиті — замовлення їде на основну, туди й пишемо.
        $id = $this->postJson('/api/inbox/v1/orders', $body, $this->authHeaders())->assertCreated()->json('order.id');
        $comment = (string) $saved->fresh()->delivery_comment;
        $this->assertStringStartsWith('Калітка з кодом 2019#, зустріне біля підʼїзду. ', $comment);
        $this->assertStringContainsString('Має заплатити 1 800 грн готівкою (замовлення №'.$id.')', $comment);

        // Адреса збігається зі збереженою, а Inbox уже написав ту саму суму в примітці — вдруге не дублюємо.
        $before = ClientAddress::create(['client_id' => $clientId, 'address' => 'Київ, вул. Нова, 7', 'is_default' => false, 'lat' => '50.4', 'lng' => '30.5',
            'delivery_comment' => 'ЗАБРАТИ 1800 грн готівкою при першій доставці']);
        $this->postJson('/api/inbox/v1/orders', $body + ['address' => ['address' => 'вул. Нова, 7']], $this->authHeaders())->assertCreated();
        $this->assertSame('ЗАБРАТИ 1800 грн готівкою при першій доставці', $before->fresh()->delivery_comment);
    }

    public function test_a_transfer_order_leaves_the_delivery_comment_alone(): void
    {
        $clientId = $this->makeClient();
        $saved = ClientAddress::create(['client_id' => $clientId, 'address' => 'Київ, вул. Стара, 1', 'is_default' => true, 'lat' => '50.45', 'lng' => '30.59', 'delivery_comment' => 'Код 12']);

        $this->postJson('/api/inbox/v1/orders', ['project_id' => $this->ids['project_id'], 'client_id' => $clientId, 'tariff_id' => $this->ids['tariff_id'],
            'calories' => 1600, 'days' => 2, 'start_date' => '2026-12-14', 'payment_method' => 'transfer'], $this->authHeaders())->assertCreated();

        $this->assertSame('Код 12', $saved->fresh()->delivery_comment);
    }
}
