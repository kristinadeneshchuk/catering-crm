<?php

namespace App\Services\Inbox;

use App\Models\Client;
use App\Models\ClientAddress;
use App\Models\Order;
use App\Models\OrderDay;
use App\Models\Project;
use App\Models\Tariff;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Створення замовлення з переписки — і з картки в чаті, і через Inbox API.
 *
 * Живе окремо навмисно: щойно з'явиться друга копія цієї логіки, вона почне
 * розходитись із першою. У проєкті вже є така історія зі статусами замовлення,
 * повторювати її не хочеться.
 *
 * Дні створюємо так само, як CreateOrder::afterCreate — підряд від старту або
 * за явним списком. Без днів замовлення не потрапляє ні у виробництво, ні в
 * логістику, тобто фактично не існує.
 */
class OrderCreator
{
    /** Ранкова / вечірня доставка. У CRM це schedule_type, а не окреме поле. */
    public const WINDOWS = [
        'morning' => 'every_day_morning',
        'evening' => 'every_day_evening',
    ];

    public function __construct(
        protected PricingService $pricing,
    ) {
    }

    /**
     * @param  array{
     *     client: Client,
     *     project: Project,
     *     tariff: Tariff,
     *     calories: int,
     *     dates: array<int, string>,
     *     discount?: array{type?: ?string, value?: float|int|null},
     *     delivery_window?: ?string,
     *     delivery_time?: ?string,
     *     discount_reason?: ?string,
     *     comment?: ?string,
     *     source?: ?string,
     *     address?: array<string, mixed>,
     * }  $data
     * @return array{order: Order, quote: array<string, mixed>}
     */
    public function create(array $data): array
    {
        $dates    = $data['dates'];
        $discount = $data['discount'] ?? ['type' => null, 'value' => null];

        // Рахуємо ДО створення: якщо ціни немає, замовлення не має з'явитись узагалі.
        $quote = $this->pricing->quote(
            $data['tariff'],
            $data['calories'],
            count($dates),
            $discount,
        );

        $order = DB::transaction(function () use ($data, $dates, $discount) {
            $order = Order::create([
                'client_id'       => $data['client']->id,
                'project'         => $data['project']->slug,
                'tariff_id'       => $data['tariff']->id,
                'calories'        => $data['calories'],
                'duration'        => count($dates),
                'start_date'      => $dates[0],
                'end_date'        => end($dates),
                'scale_factor'    => 1.0,
                'schedule_type'   => self::WINDOWS[$data['delivery_window'] ?? 'morning'] ?? self::WINDOWS['morning'],
                'delivery_time'   => $data['delivery_time'] ?? null,
                'discount_type'   => $discount['type'] ?? null,
                'discount_value'  => $discount['value'] ?? null,
                'discount_reason' => $data['discount_reason'] ?? null,
                'source'          => $data['source'] ?? null,
                'payment_method'  => $data['payment_method'] ?? null,
                'comment'         => $data['comment'] ?? null,
            ]);

            $saved      = $this->savedAddress($data['client'], $data['address'] ?? []);
            $dayAddress = $this->dayAddress($data['address'] ?? [], $saved);

            foreach ($dates as $date) {
                OrderDay::firstOrCreate(
                    ['order_id' => $order->id, 'date' => $date],
                    $dayAddress,
                );
            }

            $order->refresh()->recomputeStatus();
            $order = $order->refresh();

            if (($data['payment_method'] ?? null) === 'cash') {
                $this->noteCashOnAddress($saved ?? $this->routeAddress($data['client']), $order);
            }

            return $order;
        });

        return ['order' => $order, 'quote' => $quote];
    }

    /**
     * Дати доставки: явний список («рвані» дні) або підряд від start_date.
     *
     * @return array<int, string>
     */
    public function resolveDates(string $startDate, int $days, ?array $explicit = null): array
    {
        if (! empty($explicit)) {
            $dates = collect($explicit)
                ->map(fn ($d) => Carbon::parse($d)->toDateString())
                ->unique()
                ->sort()
                ->values()
                ->all();

            if ($dates === []) {
                throw ValidationException::withMessages([
                    'delivery_days' => 'Список днів доставки порожній.',
                ]);
            }

            return $dates;
        }

        $start = Carbon::parse($startDate);

        return collect(range(0, max(1, $days) - 1))
            ->map(fn (int $i) => $start->copy()->addDays($i)->toDateString())
            ->all();
    }

    /**
     * Тариф має належати саме цьому бренду — інакше замовлення A Food
     * порахується за цінами u-fit.
     */
    public function tariffForProject(int $tariffId, Project $project): Tariff
    {
        $tariff = Tariff::where('id', $tariffId)->where('is_active', true)->first();

        if (! $tariff) {
            throw ValidationException::withMessages([
                'tariff_id' => 'Тариф не знайдено або він неактивний.',
            ]);
        }

        if ($tariff->project !== $project->slug) {
            throw ValidationException::withMessages([
                'tariff_id' => "Тариф «{$tariff->name}» не належить бренду «{$project->name}».",
            ]);
        }

        return $tariff;
    }

    /**
     * Збережена адреса клієнта для адреси з Inbox: наявна (якщо вулиця й будинок збігаються) або нова.
     *
     * Без цього адреса лишалась просто рядком у днях замовлення: маршрут не знаходив її серед
     * збережених адрес і віз на основну, тобто на стару. Нова адреса стає основною лише тоді,
     * коли інших у клієнта немає — зміну основної при кількох адресах вирішує менеджер.
     */
    public function savedAddress(Client $client, array $address): ?ClientAddress
    {
        $text = trim((string) ($address['address'] ?? ''));
        if ($text === '') {
            return null;
        }

        $existing = $client->addresses()->orderByDesc('is_default')->orderBy('id')->get();
        $wanted = self::addressTokens($text);

        if ($wanted['words'] && $wanted['numbers']) {
            foreach ($existing as $candidate) {
                $have = self::addressTokens((string) $candidate->address);
                $all  = array_merge($have['words'], $have['numbers']);
                if (! array_diff($wanted['words'], $all) && ! array_diff($wanted['numbers'], $have['numbers'])) {
                    return $candidate;
                }
            }
        }

        return ClientAddress::create([
            'client_id'         => $client->id,
            'label'             => 'Inbox',
            'address'           => $text,
            'address_entrance'  => $address['entrance'] ?? null,
            'address_apartment' => $address['apartment'] ?? null,
            'address_floor'     => $address['floor'] ?? null,
            'delivery_comment'  => \App\Support\CourierNote::clean($address['handoff'] ?? $address['delivery_comment'] ?? null),
            'is_default'        => $existing->isEmpty(),
        ]);
    }

    /** Адреса, на яку поїде замовлення без власної адреси: основна, а якщо основної немає — єдина. */
    private function routeAddress(Client $client): ?ClientAddress
    {
        $all = $client->addresses()->orderByDesc('is_default')->orderBy('id')->get();

        return $all->firstWhere('is_default', true) ?? ($all->count() === 1 ? $all->first() : null);
    }

    /**
     * Готівка: у «Коментар для доставки» збереженої адреси дописуємо, скільки клієнт має заплатити —
     * саме цей коментар курʼєр бачить у маршруті. Наявний текст не чіпаємо; та сама сума вдруге не пишеться.
     */
    private function noteCashOnAddress(?ClientAddress $address, Order $order): void
    {
        $amount = (int) round((float) $order->final_price);
        if (! $address || $amount <= 0) {
            return;
        }

        $current = trim((string) $address->delivery_comment);
        $squeezed = preg_replace('/[\s\x{00A0}\x{202F}]+/u', '', mb_strtolower($current));
        if (str_contains($squeezed, $amount.'грн')) {
            return;
        }

        $line = 'Має заплатити '.number_format($amount, 0, '.', ' ').' грн готівкою (замовлення №'.$order->id.')';
        $address->update(['delivery_comment' => $current === '' ? $line : rtrim($current, " .\n").'. '.$line]);
    }

    /** Вулиця й номер будинку з тексту адреси — для звірки, без «вул.», міста, району тощо. */
    private static function addressTokens(string $text): array
    {
        $text = mb_strtolower($text);
        $text = preg_replace('/[ʼ’\'`"«»]/u', '', $text);
        $text = preg_replace('/(\d)\s*[-\/]?\s*([а-яіїєґa-z])(?![а-яіїєґa-z])/u', '$1$2', $text);
        $generic = ['вулиця', 'вул', 'улица', 'проспект', 'просп', 'провулок', 'пров', 'переулок', 'бульвар', 'бул', 'площа', 'шосе', 'набережна', 'проїзд',
            'місто', 'город', 'київ', 'киев', 'україна', 'украина', 'село', 'будинок', 'буд', 'дом', 'район', 'область', 'обл'];
        $words = $numbers = [];
        foreach (preg_split('/[^\p{L}\p{N}]+/u', $text, -1, PREG_SPLIT_NO_EMPTY) as $token) {
            if (preg_match('/^\d+[\p{L}]?$/u', $token)) {
                // Поштовий індекс (5 цифр) — не номер будинку.
                if (! preg_match('/^\d{5}$/', $token)) {
                    $numbers[] = $token;
                }
            } elseif (mb_strlen($token) >= 4 && ! in_array($token, $generic, true)) {
                $words[] = $token;
            }
        }

        return ['words' => array_values(array_unique($words)), 'numbers' => array_values(array_unique($numbers))];
    }

    /**
     * Адреса на кожен день замовлення, якщо її передали. Домофон і спосіб
     * передачі окремих полів у CRM не мають — складаємо структурований коментар.
     */
    public function dayAddress(array $address, ?ClientAddress $saved = null): array
    {
        if (empty($address['address'])) {
            return [];
        }

        // Маршрут шукає точку за ТОЧНИМ текстом адреси дня серед збережених адрес клієнта,
        // тому в день пишемо текст збереженої адреси, а не те, як її набрали в чаті.
        if ($saved) {
            $address['address'] = $saved->address;
        }

        $lines = [];

        if (! empty($address['intercom'])) {
            $lines[] = 'Домофон: '.$address['intercom'];
        }

        $handoff = \App\Support\CourierNote::clean($address['handoff'] ?? $address['delivery_comment'] ?? null);
        if (! empty($handoff)) {
            $lines[] = 'Передача: '.$handoff;
        }

        return array_filter([
            'address'           => $address['address'],
            'address_entrance'  => $address['entrance'] ?? null,
            'address_apartment' => $address['apartment'] ?? null,
            'address_floor'     => $address['floor'] ?? null,
            'delivery_comment'  => $lines ? implode("\n", $lines) : null,
        ], fn ($v) => $v !== null && $v !== '');
    }
}
