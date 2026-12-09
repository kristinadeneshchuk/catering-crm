<?php

namespace App\Services\Inbox;

use App\Models\Order;
use App\Models\OrderDay;
use App\Services\ScheduleService;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Прості зміни чинного замовлення з Inbox: перенести день, змінити адресу або
 * проміжок доставки на окремі дні.
 *
 * Це ті самі дії, які менеджер робить у календарі замовлення (OrderCalendar):
 * день переїжджає оновленням OrderDay.date, адреса й час — полями самого дня.
 * Кількість днів і сума замовлення при цьому НЕ змінюються, тож грошей це не
 * чіпає. end_date і статус перераховує OrderDayObserver (paused — sticky, його
 * ми взагалі не редагуємо).
 *
 * Чого тут свідомо немає: скорочення й подовження замовлення, зміна вікна
 * ранок ↔ вечір, індивідуальні меню (страви привʼязані до дат) — це лишається
 * менеджеру.
 *
 * Кожна дія спершу перевіряється (plan), і лише потім виконується (apply).
 * dry_run з контролера викликає тільки plan — так Inbox дізнається, чи можна,
 * нічого не змінюючи.
 */
class OrderChanger
{
    /** Після цієї години зміни на завтрашню доставку вже не приймаємо: кухня й маршрути в роботі. */
    public const CUTOFF_HOUR = 11;

    /** Перенести день можна не далі ніж на стільки днів за останній день замовлення. */
    public const MAX_SHIFT_DAYS = 30;

    public const ACTIONS = ['move_day', 'day_address', 'day_time'];

    public function __construct(private OrderCreator $creator) {}

    /**
     * Чи можна виконати зміну і що саме буде зроблено. Нічого не змінює.
     *
     * @return array{ok: bool, reason?: string, summary?: string, days?: array<int, string>, to?: string}
     */
    public function plan(Order $order, array $change, ?Carbon $now = null): array
    {
        $now ??= now();

        if (! in_array($order->status, ['new', 'active'], true)) {
            return $this->no('замовлення не активне (статус «'.($order->status ?: '—').'») — зміни робить менеджер');
        }

        return match ($change['action'] ?? null) {
            'move_day'    => $this->planMove($order, $change, $now),
            'day_address' => $this->planAddress($order, $change, $now),
            'day_time'    => $this->planTime($order, $change, $now),
            default       => $this->no('невідома дія'),
        };
    }

    /**
     * Виконує зміну. Перевірка — та сама, що в plan, усередині транзакції.
     *
     * @return array{ok: bool, reason?: string, summary?: string, days?: array<int, string>, to?: string}
     */
    public function apply(Order $order, array $change, ?Carbon $now = null): array
    {
        $now ??= now();

        return DB::transaction(function () use ($order, $change, $now) {
            $order = Order::whereKey($order->id)->lockForUpdate()->firstOrFail();
            $plan  = $this->plan($order, $change, $now);

            if (! $plan['ok']) {
                return $plan;
            }

            // Порівнюємо дати в PHP: у колонці date може лежати і «2026-12-14», і «2026-12-14 00:00:00» — whereIn це не зведе.
            $days = OrderDay::where('order_id', $order->id)->orderBy('date')->get()
                ->filter(fn (OrderDay $day) => in_array(Carbon::parse($day->date)->toDateString(), $plan['days'], true))
                ->values();

            if ($days->count() !== count($plan['days'])) {
                return $this->no('дні замовлення змінились, поки готували зміну — спробуйте ще раз');
            }

            switch ($change['action']) {
                case 'move_day':
                    $wasFirst = $order->start_date
                        && Carbon::parse($order->start_date)->toDateString() === $plan['days'][0];

                    // Оновлення дати, а не delete+create: день зберігає свої адресу, знижку й історію,
                    // а OrderDayObserver сам перераховує end_date і статус.
                    $days->first()->update(['date' => $plan['to']]);

                    if ($wasFirst) {
                        $first = OrderDay::where('order_id', $order->id)->min('date');
                        $order->refresh()->update(['start_date' => Carbon::parse($first)->toDateString()]);
                    }
                    break;

                case 'day_address':
                    $fields = $this->creator->dayAddress($change['address'], $this->creator->savedAddress($order->client, $change['address']));
                    // Поля, яких клієнт не назвав, очищаємо: стара квартира з новою вулицею — гірше, ніж порожньо.
                    $fields += ['address_entrance' => null, 'address_apartment' => null, 'address_floor' => null, 'delivery_comment' => null];
                    $days->each(fn (OrderDay $day) => $day->update($fields));
                    break;

                case 'day_time':
                    $days->each(fn (OrderDay $day) => $day->update(['delivery_time' => $change['delivery_time']]));
                    break;
            }

            activity('order')
                ->performedOn($order)
                ->withProperties(['change' => $change, 'days' => $plan['days'], 'to' => $plan['to'] ?? null])
                ->log('Inbox: '.$plan['summary']);

            return $plan;
        });
    }

    // --- перенос дня -------------------------------------------------------

    private function planMove(Order $order, array $change, Carbon $now): array
    {
        if ($order->usesPersonalMenu()) {
            return $this->no('індивідуальне меню: страви привʼязані до дат — день переносить менеджер');
        }

        $from = $this->date($change['from'] ?? null);
        if (! $from) {
            return $this->no('не вказано, який день переносити');
        }

        $day = $this->day($order, $from);
        if (! $day) {
            return $this->no("у замовленні немає дня {$this->human($from)}");
        }
        if ($why = $this->locked($day, $now)) {
            return $this->no("день {$this->human($from)}: {$why}");
        }

        $taken = $this->dates($order);
        $last  = Carbon::parse(max($taken));

        $to = $this->date($change['to'] ?? null);
        if (! $to) {
            // «Пропустіть день» без нової дати — день іде в кінець замовлення, тим самим ритмом (будні чи щодня).
            $to = $this->nextSlot($taken, $last);
        }

        if ($to->toDateString() === $from->toDateString()) {
            return $this->no('нова дата збігається зі старою');
        }
        if (in_array($to->toDateString(), $taken, true)) {
            return $this->no("на {$this->human($to)} у замовленні вже є день");
        }
        if ($order->start_date && $to->lt(Carbon::parse($order->start_date)->startOfDay()) ) {
            return $this->no('нова дата раніша за початок замовлення');
        }
        if ($to->gt($last->copy()->addDays(self::MAX_SHIFT_DAYS))) {
            return $this->no('нова дата надто далеко від кінця замовлення');
        }

        $probe = new OrderDay(['order_id' => $order->id, 'date' => $to->toDateString()]);
        $probe->setRelation('order', $order);
        if ($why = $this->locked($probe, $now)) {
            return $this->no("нова дата {$this->human($to)}: {$why}");
        }

        return [
            'ok'      => true,
            'summary' => "день {$this->human($from)} перенесено на {$this->human($to)}",
            'days'    => [$from->toDateString()],
            'to'      => $to->toDateString(),
        ];
    }

    /** Наступна вільна дата після останнього дня: без вихідних, якщо в замовленні їх і так немає. */
    private function nextSlot(array $taken, Carbon $last): Carbon
    {
        $weekdaysOnly = collect($taken)->every(fn (string $d) => ! Carbon::parse($d)->isWeekend());

        $next = $last->copy()->addDay();
        while ($weekdaysOnly && $next->isWeekend()) {
            $next->addDay();
        }

        return $next;
    }

    // --- адреса й час на окремі дні ----------------------------------------

    private function planAddress(Order $order, array $change, Carbon $now): array
    {
        $address = trim((string) ($change['address']['address'] ?? ''));
        if ($address === '') {
            return $this->no('не вказано нову адресу');
        }

        $picked = $this->pick($order, $change, $now);
        if (! $picked['ok']) {
            return $picked;
        }

        return [
            'ok'      => true,
            'summary' => 'адреса доставки на '.$this->span($picked['days']).': '.$address,
            'days'    => $picked['days'],
        ];
    }

    private function planTime(Order $order, array $change, Carbon $now): array
    {
        $time  = trim((string) ($change['delivery_time'] ?? ''));
        $slots = ScheduleService::getTimeSlots($order->schedule_type);

        if ($time === '' || ! array_key_exists($time, $slots)) {
            $window = ScheduleService::isEvening($order->schedule_type) ? 'вечірньої' : 'ранкової';

            return $this->no("проміжку «{$time}» немає серед слотів {$window} доставки — зміну вікна робить менеджер");
        }

        $picked = $this->pick($order, $change, $now);
        if (! $picked['ok']) {
            return $picked;
        }

        return [
            'ok'      => true,
            'summary' => 'час доставки на '.$this->span($picked['days']).': '.$time,
            'days'    => $picked['days'],
        ];
    }

    /**
     * Дні, яких стосується зміна: названі клієнтом або всі, що ще не в роботі.
     * Якщо хоч один названий день уже не змінити — відмовляємо цілком, а не міняємо частину.
     */
    private function pick(Order $order, array $change, Carbon $now): array
    {
        $asked = collect($change['dates'] ?? [])->map(fn ($d) => $this->date($d))->filter()->values();

        if ($asked->isEmpty()) {
            $open = OrderDay::where('order_id', $order->id)->orderBy('date')->get()
                ->each(fn (OrderDay $day) => $day->setRelation('order', $order))
                ->filter(fn (OrderDay $day) => $this->locked($day, $now) === null)
                ->map(fn (OrderDay $day) => Carbon::parse($day->date)->toDateString())
                ->values()->all();

            return $open
                ? ['ok' => true, 'days' => $open]
                : $this->no('у замовленні не лишилось днів, які ще можна змінити');
        }

        $dates = [];
        foreach ($asked as $date) {
            $day = $this->day($order, $date);
            if (! $day) {
                return $this->no("у замовленні немає дня {$this->human($date)}");
            }
            if ($why = $this->locked($day, $now)) {
                return $this->no("день {$this->human($date)}: {$why}");
            }
            $dates[] = $date->toDateString();
        }

        return ['ok' => true, 'days' => array_values(array_unique($dates))];
    }

    // --- спільне ------------------------------------------------------------

    /** Чому день уже не можна чіпати; null — можна. */
    private function locked(OrderDay $day, Carbon $now): ?string
    {
        if ($day->delivery_date_override) {
            return 'доставку цього дня менеджер уже переносив вручну';
        }
        if ($day->ant_route_id || $day->ant_route_num) {
            return 'день уже стоїть у маршруті курʼєра';
        }

        $delivery = $day->resolveDeliveryDate()->startOfDay();
        $today    = $now->copy()->startOfDay();

        if ($delivery->lte($today)) {
            return 'доставка вже сьогодні або була';
        }
        if ($delivery->equalTo($today->copy()->addDay()) && $now->hour >= self::CUTOFF_HOUR) {
            return 'доставка вже завтра, а після '.self::CUTOFF_HOUR.':00 кухня й маршрути в роботі';
        }

        return null;
    }

    private function day(Order $order, Carbon $date): ?OrderDay
    {
        $day = OrderDay::where('order_id', $order->id)->whereDate('date', $date->toDateString())->first();
        $day?->setRelation('order', $order);

        return $day;
    }

    /** @return array<int, string> дати днів замовлення, Y-m-d */
    private function dates(Order $order): array
    {
        return OrderDay::where('order_id', $order->id)->orderBy('date')->pluck('date')
            ->map(fn ($d) => Carbon::parse($d)->toDateString())->all();
    }

    private function date(mixed $value): ?Carbon
    {
        if (! is_string($value) || ! preg_match('/^\d{4}-\d{2}-\d{2}$/', $value)) {
            return null;
        }

        try {
            return Carbon::createFromFormat('Y-m-d', $value)->startOfDay();
        } catch (\Throwable) {
            return null;
        }
    }

    private function human(Carbon $date): string
    {
        return $date->format('d.m');
    }

    /** «10.12», «10.12–12.12 (3 дн.)» */
    private function span(array $days): string
    {
        $first = Carbon::parse($days[0])->format('d.m');
        if (count($days) === 1) {
            return $first;
        }

        return $first.'–'.Carbon::parse(end($days))->format('d.m').' ('.count($days).' дн.)';
    }

    private function no(string $reason): array
    {
        return ['ok' => false, 'reason' => $reason];
    }
}
