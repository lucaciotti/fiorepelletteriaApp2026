<?php

use App\Models\Customer;
use App\Models\Operator;
use App\Models\Order;
use App\Models\OrderRow;
use App\Models\ProcessType;
use App\Models\Product;
use App\Models\WorkOrder;
use App\Statistics\OperatorStatQuery;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;

uses(RefreshDatabase::class);

/**
 * @return array{customer: Customer, product: Product, operator: Operator, order: Order, processType: ProcessType}
 */
function makeOperatorStatContext(string $suffix = ''): array
{
    $customer = Customer::create(['name' => 'Cliente Op'.$suffix]);
    $product = Product::create(['code' => 'OP'.$suffix, 'description' => 'Prodotto Op'.$suffix]);
    $operator = Operator::create(['name' => 'Operatore'.$suffix, 'description' => 'Op']);
    $order = Order::create(['number' => 'OP'.$suffix, 'customer_id' => $customer->id]);
    $processType = ProcessType::create(['description' => 'Lavorazione'.$suffix]);

    return compact('customer', 'product', 'operator', 'order', 'processType');
}

/**
 * @param  array{customer: Customer, product: Product, operator: Operator, order: Order, processType: ProcessType}  $context
 */
function makeOperatorStatWorkOrder(array $context, float $rowQuantity, float $minutes, array $overrides = []): WorkOrder
{
    $orderRow = OrderRow::create([
        'order_id' => $context['order']->id,
        'product_id' => $context['product']->id,
        'quantity' => $rowQuantity,
    ]);

    return WorkOrder::create(array_merge([
        'operator_id' => $context['operator']->id,
        'order_id' => $context['order']->id,
        'order_row_id' => $orderRow->id,
        'process_type_id' => $context['processType']->id,
        'start_at' => Carbon::parse('2026-03-02 08:00:00'),
        'end_at' => Carbon::parse('2026-03-02 10:00:00'),
        'total_minutes' => $minutes,
    ], $overrides));
}

function operatorStatPeriod(): array
{
    return [Carbon::parse('2026-03-01 00:00:00'), Carbon::parse('2026-03-31 23:59:59')];
}

it('somma minuti e pezzi per operatore', function () {
    $context = makeOperatorStatContext();
    makeOperatorStatWorkOrder($context, 10, 120);
    makeOperatorStatWorkOrder($context, 10, 60);

    [$from, $to] = operatorStatPeriod();

    $rows = app(OperatorStatQuery::class)->aggregate(['operator_id'], $from, $to);

    expect($rows)->toHaveCount(1)
        ->and((float) $rows[0]['total_minutes'])->toBe(180.0)
        ->and((float) $rows[0]['quantity'])->toBe(20.0)
        ->and((int) $rows[0]['work_orders'])->toBe(2);
});

it('non conta due volte la quantità della riga d\'ordine quando più lavorazioni la usano', function () {
    $context = makeOperatorStatContext();
    $first = makeOperatorStatWorkOrder($context, 8, 100);

    // seconda lavorazione dello stesso operatore sulla stessa riga d'ordine
    WorkOrder::create([
        'operator_id' => $context['operator']->id,
        'order_id' => $context['order']->id,
        'order_row_id' => $first->order_row_id,
        'process_type_id' => $context['processType']->id,
        'start_at' => Carbon::parse('2026-03-02 11:00:00'),
        'end_at' => Carbon::parse('2026-03-02 12:00:00'),
        'total_minutes' => 60,
    ]);

    [$from, $to] = operatorStatPeriod();

    $rows = app(OperatorStatQuery::class)->aggregate(['operator_id'], $from, $to);

    expect((float) $rows[0]['quantity'])->toBe(8.0)
        ->and((float) $rows[0]['total_minutes'])->toBe(160.0)
        ->and((int) $rows[0]['work_orders'])->toBe(2);
});

it('esclude le lavorazioni non concluse', function () {
    $context = makeOperatorStatContext();
    makeOperatorStatWorkOrder($context, 5, 60, ['end_at' => null]);

    [$from, $to] = operatorStatPeriod();

    expect(app(OperatorStatQuery::class)->aggregate(['operator_id'], $from, $to))->toBeEmpty();
});

it('include le lavorazioni che si sovrappongono al periodo', function () {
    $context = makeOperatorStatContext();

    // inizia prima del periodo, termina dentro
    makeOperatorStatWorkOrder($context, 4, 90, [
        'start_at' => Carbon::parse('2026-02-27 22:00:00'),
        'end_at' => Carbon::parse('2026-03-01 02:00:00'),
    ]);

    // completamente fuori dal periodo
    makeOperatorStatWorkOrder($context, 4, 90, [
        'start_at' => Carbon::parse('2026-02-01 08:00:00'),
        'end_at' => Carbon::parse('2026-02-01 09:00:00'),
    ]);

    [$from, $to] = operatorStatPeriod();

    $rows = app(OperatorStatQuery::class)->aggregate(['operator_id'], $from, $to);

    expect($rows)->toHaveCount(1)
        ->and((float) $rows[0]['total_minutes'])->toBe(90.0);
});

it('filtra per operatore e separa i livelli lavorazione e prodotto', function () {
    $contextA = makeOperatorStatContext('A');
    makeOperatorStatWorkOrder($contextA, 6, 120);
    makeOperatorStatWorkOrder($contextA, 6, 120, [
        'process_type_id' => ProcessType::create(['description' => 'Seconda'])->id,
        'order_row_id' => OrderRow::create([
            'order_id' => $contextA['order']->id,
            'product_id' => Product::create(['code' => 'ALT', 'description' => 'Altro'])->id,
            'quantity' => 2,
        ])->id,
    ]);

    $contextB = makeOperatorStatContext('B');
    makeOperatorStatWorkOrder($contextB, 3, 30);

    [$from, $to] = operatorStatPeriod();
    $query = app(OperatorStatQuery::class);

    expect($query->aggregate(['operator_id'], $from, $to, [$contextA['operator']->id]))->toHaveCount(1);

    $byProcess = $query->aggregate(['operator_id', 'process_type_id'], $from, $to, [$contextA['operator']->id]);
    expect($byProcess)->toHaveCount(2);

    $byProduct = $query->aggregate(['operator_id', 'process_type_id', 'product_id'], $from, $to, [$contextA['operator']->id]);
    expect($byProduct)->toHaveCount(2)
        ->and(array_sum(array_map(fn (array $row): float => (float) $row['quantity'], $byProduct)))->toBe(8.0);
});
