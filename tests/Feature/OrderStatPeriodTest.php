<?php

use App\Livewire\OrderStat\StatTable;
use App\Models\Customer;
use App\Models\Operator;
use App\Models\Order;
use App\Models\OrderRow;
use App\Models\ProcessType;
use App\Models\Product;
use App\Models\WorkOrder;
use App\Statistics\OrderStatState;
use App\Statistics\WorkOrderStatsQuery;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Livewire\Livewire;

uses(RefreshDatabase::class);

/**
 * @return array{0: Customer, 1: Product, 2: Operator, 3: ProcessType}
 */
function makeOrderStatBase(): array
{
    return [
        Customer::create(['name' => 'Cliente OS']),
        Product::create(['code' => 'OS1', 'description' => 'Prodotto OS']),
        Operator::create(['name' => 'Operatore OS', 'description' => 'Op']),
        ProcessType::create(['description' => 'Taglio OS']),
    ];
}

function makeOrderStatWorkOrder(array $base, Order $order, string $start, string $end, float $minutes): WorkOrder
{
    [$customer, $product, $operator, $processType] = $base;

    $row = OrderRow::create([
        'order_id' => $order->id,
        'product_id' => $product->id,
        'quantity' => 10,
    ]);

    return WorkOrder::create([
        'operator_id' => $operator->id,
        'order_id' => $order->id,
        'order_row_id' => $row->id,
        'process_type_id' => $processType->id,
        'start_at' => Carbon::parse($start),
        'end_at' => Carbon::parse($end),
        'total_minutes' => $minutes,
    ]);
}

it('filtra le lavorazioni concluse nel periodo', function () {
    $base = makeOrderStatBase();
    $order = Order::create(['number' => 'P1', 'customer_id' => $base[0]->id]);

    makeOrderStatWorkOrder($base, $order, '2026-01-10 08:00:00', '2026-01-10 10:00:00', 120);
    makeOrderStatWorkOrder($base, $order, '2026-06-10 08:00:00', '2026-06-10 10:00:00', 60);

    $query = app(WorkOrderStatsQuery::class);
    $columns = ['customer_id', 'order_id', 'product_id', 'process_type_id'];

    $all = $query->aggregate($columns, $columns);
    expect($all)->toHaveCount(1)
        ->and((float) $all[0]['total_minutes'])->toBe(180.0);

    $january = $query->aggregate($columns, $columns, [], [
        Carbon::parse('2026-01-01')->startOfDay(),
        Carbon::parse('2026-01-31')->endOfDay(),
    ]);
    expect($january)->toHaveCount(1)
        ->and((float) $january[0]['total_minutes'])->toBe(120.0);

    // Solo le lavorazioni il cui end_at cade nel periodo: quella di gennaio
    // (finita il 10 alle 10:00) non entra in un periodo che chiude alle 09:59.
    $beforeEnd = $query->aggregate($columns, $columns, [], [
        Carbon::parse('2026-01-10 00:00:00'),
        Carbon::parse('2026-01-10 09:59:00'),
    ]);
    expect($beforeEnd)->toBe([]);

    $onEnd = $query->aggregate($columns, $columns, [], [
        Carbon::parse('2026-01-10')->startOfDay(),
        Carbon::parse('2026-01-10')->endOfDay(),
    ]);
    expect($onEnd)->toHaveCount(1)
        ->and((float) $onEnd[0]['total_minutes'])->toBe(120.0);

    // La lavorazione iniziata a gennaio ma conclusa a giugno non è di gennaio.
    $startedInJanuary = $query->aggregate($columns, $columns, [], [
        Carbon::parse('2026-01-01')->startOfDay(),
        Carbon::parse('2026-02-28')->endOfDay(),
    ]);
    expect($startedInJanuary)->toHaveCount(1)
        ->and((float) $startedInJanuary[0]['total_minutes'])->toBe(120.0);

    $empty = $query->aggregate($columns, $columns, [], [
        Carbon::parse('2026-03-01')->startOfDay(),
        Carbon::parse('2026-03-31')->endOfDay(),
    ]);
    expect($empty)->toBe([]);
});

it('interpreta la stringa del periodo nel formato del date range picker', function () {
    session()->forget('orderstat.form.filter.period');

    expect(OrderStatState::period())->toBe([null, null]);

    OrderStatState::setPeriod('01/03/2026 - 31/03/2026');

    [$from, $to] = OrderStatState::period();

    expect($from->format('Y-m-d H:i:s'))->toBe('2026-03-01 00:00:00')
        ->and($to->format('Y-m-d H:i:s'))->toBe('2026-03-31 23:59:59');

    OrderStatState::setPeriod(null);

    expect(OrderStatState::period())->toBe([null, null]);
});

it('ordina per numero d\'ordine decrescente nel raggruppamento cliente-ordine-prodotto-lavorazione', function () {
    $base = makeOrderStatBase();

    $first = Order::create(['number' => '0001', 'customer_id' => $base[0]->id]);
    $second = Order::create(['number' => '0002', 'customer_id' => $base[0]->id]);

    makeOrderStatWorkOrder($base, $first, '2026-01-05 08:00:00', '2026-01-05 10:00:00', 60);
    makeOrderStatWorkOrder($base, $second, '2026-01-06 08:00:00', '2026-01-06 10:00:00', 90);

    OrderStatState::setGroupType('customer_id-order_id-product_id-process_type_id');
    OrderStatState::setPeriod(null);

    $numbers = Livewire::test(StatTable::class)
        ->instance()
        ->getTableRecords()
        ->filter(fn (array $record): bool => $record['lvl'] === 2)
        ->pluck('number')
        ->values()
        ->all();

    expect($numbers)->toBe(['0002', '0001']);
});
