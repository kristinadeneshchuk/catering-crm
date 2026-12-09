<?php

namespace App\Http\Controllers\Api\Inbox\V1;

use App\Http\Controllers\Controller;
use App\Models\Order;
use App\Models\OrderDay;
use App\Services\Inbox\OrderChanger;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Прості зміни чинного замовлення з Inbox: перенос дня, адреса чи час на
 * окремі дні. Уся логіка й перевірки — в OrderChanger.
 *
 * dry_run=true лише відповідає, чи можна і що буде зроблено. Відмова — це
 * 422 з причиною людською мовою: Inbox показує її менеджеру як є.
 */
class OrderChangeController extends Controller
{
    public function store(Request $request, Order $order, OrderChanger $changer): JsonResponse
    {
        $data = $request->validate([
            'action'            => ['required', Rule::in(OrderChanger::ACTIONS)],
            'dry_run'           => ['nullable', 'boolean'],
            'from'              => ['nullable', 'date_format:Y-m-d'],
            'to'                => ['nullable', 'date_format:Y-m-d'],
            'dates'             => ['nullable', 'array', 'max:60'],
            'dates.*'           => ['date_format:Y-m-d'],
            'delivery_time'     => ['nullable', 'string', 'max:32'],
            'address'           => ['nullable', 'array'],
            'address.address'   => ['nullable', 'string', 'max:255'],
            'address.entrance'  => ['nullable', 'string', 'max:32'],
            'address.apartment' => ['nullable', 'string', 'max:32'],
            'address.floor'     => ['nullable', 'string', 'max:32'],
            'address.intercom'  => ['nullable', 'string', 'max:64'],
            'address.handoff'   => ['nullable', 'string', 'max:255'],
        ]);

        $dryRun = (bool) ($data['dry_run'] ?? false);
        $result = $dryRun ? $changer->plan($order, $data) : $changer->apply($order, $data);

        if (! $result['ok']) {
            return response()->json(['ok' => false, 'message' => $result['reason']], 422);
        }

        $order->refresh();

        return response()->json([
            'ok'      => true,
            'applied' => ! $dryRun,
            'summary' => $result['summary'],
            'days'    => $result['days'],
            'to'      => $result['to'] ?? null,
            'order'   => [
                'id'            => $order->id,
                'status'        => $order->status,
                'start_date'    => $order->start_date ? \Carbon\Carbon::parse($order->start_date)->toDateString() : null,
                'end_date'      => $order->end_date ? \Carbon\Carbon::parse($order->end_date)->toDateString() : null,
                'delivery_days' => OrderDay::where('order_id', $order->id)->orderBy('date')->pluck('date')
                    ->map(fn ($d) => \Carbon\Carbon::parse($d)->toDateString())->all(),
            ],
        ]);
    }
}
