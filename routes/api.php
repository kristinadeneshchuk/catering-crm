<?php

use App\Http\Controllers\Api\Inbox\V1\ClientController;
use App\Http\Controllers\Api\Inbox\V1\InvoiceController;
use App\Http\Controllers\Api\Inbox\V1\OrderChangeController;
use App\Http\Controllers\Api\Inbox\V1\OrderController;
use App\Http\Controllers\Api\Inbox\V1\PaymentClaimController;
use App\Http\Controllers\Api\Inbox\V1\ProjectController;
use App\Http\Controllers\Api\Inbox\V1\QuoteController;
use App\Http\Controllers\Api\Inbox\V1\RouteStopController;
use App\Http\Controllers\Api\Lunch\LunchApiController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Inbox API v1
|--------------------------------------------------------------------------
|
| Інтеграція з зовнішньою системою листування (Telegram Inbox). Менеджер веде
| діалог у Telegram, а замовлення, клієнти і — головне — ціни живуть тут.
|
| Каскад: проєкт → тариф → діапазон калорій → дні → розрахунок → замовлення.
| Суму рахує тільки CRM, Inbox її ніколи не вигадує.
|
*/

Route::prefix('inbox/v1')
    ->middleware('inbox.token')
    ->group(function () {
        Route::get('projects', [ProjectController::class, 'index']);
        Route::get('projects/{project}/catalog', [ProjectController::class, 'catalog']);

        Route::post('quotes', QuoteController::class);

        Route::get('clients/search', [ClientController::class, 'search']);
        Route::get('clients/by-channel/{channel}/{externalId}', [ClientController::class, 'byChannel']);
        Route::get('clients/{client}', [ClientController::class, 'show']);
        Route::post('clients', [ClientController::class, 'store']);
        Route::post('clients/{client}/channels', [ClientController::class, 'attachChannel']);
        Route::get('clients/{client}/orders', [ClientController::class, 'orders']);

        Route::post('orders', [OrderController::class, 'store']);
        // Прості зміни чинного замовлення: перенос дня, адреса чи час на окремі дні.
        // Сума й кількість днів не змінюються; dry_run=true лише перевіряє.
        Route::post('orders/{order}/changes', [OrderChangeController::class, 'store']);
        Route::post('orders/{order}/invoice', [InvoiceController::class, 'store']);
        Route::get('invoice-recipients', [InvoiceController::class, 'recipients']);

        // Заяви про оплату: агент лише фіксує слова клієнта. Ставити оплату він не
        // може — це робить менеджер у CRM.
        Route::post('orders/{order}/payment-claims', [PaymentClaimController::class, 'store']);
        Route::get('orders/{order}/payment', [PaymentClaimController::class, 'show']);
        Route::get('orders/{order}/route-stop', [RouteStopController::class, 'show']);
    });

/*
|--------------------------------------------------------------------------
| Lunch API
|--------------------------------------------------------------------------
|
| Міст до Lunch Hub — сервісу корпоративних обідів. Він тримає власні техкартки,
| але рахує їх з наших закупівельних цін, тож тягне звідси каталог страв і
| довідник інгредієнтів. Назад віддає зведення «скільки чого готувати».
|
| Каталог — тільки читання. Загальне зведення (kitchen-plan) лягає у файл;
| обіди по компаніях (orders) — у власні таблиці lunch_orders.
|
*/

Route::prefix('lunch')
    ->middleware('lunch.token')
    ->group(function () {
        Route::get('dishes', [LunchApiController::class, 'dishes']);
        Route::get('ingredients', [LunchApiController::class, 'ingredients']);
        Route::get('cycle-menu', [LunchApiController::class, 'cycleMenu']);
        Route::post('kitchen-plan', [LunchApiController::class, 'kitchenPlan']);
        Route::post('orders', [LunchApiController::class, 'orders']);
    });

/*
|--------------------------------------------------------------------------
| ШІ-агенти
|--------------------------------------------------------------------------
|
| Агент пропонує → людина погоджує в CRM чи кнопкою в Telegram → CRM виконує.
| У бойові дані агент напряму не пише.
|
*/

Route::prefix('agents/v1')
    ->middleware('agent.token')
    ->controller(\App\Http\Controllers\Api\Agents\AgentApiController::class)
    ->group(function () {
        Route::get('me', 'me');
        Route::get('tasks', 'tasks');
        Route::patch('tasks/{task}', 'updateTask');
        Route::post('proposals', 'propose');
        Route::get('proposals', 'proposals');
        Route::post('reports', 'report');
        Route::post('messages', 'say');
        Route::get('messages', 'messages');
        Route::get('files/{message}/{index}', 'file');
        Route::get('dishes', 'dishes');
        Route::get('memory', 'memory');
        Route::put('memory/{key}', 'remember')->where('key', '.+');
        Route::delete('memory/{key}', 'forget')->where('key', '.+');
    });

// Вебхук подій Inbox → агент «Переписки». Без токена: перевіряє HMAC-підпис сам.
Route::post('agents/inbox-events', \App\Http\Controllers\Webhooks\InboxEventsController::class)
    ->middleware('throttle:600,1');

