<?php

use App\Models\Customer;
use App\Models\Operator;
use App\Models\Order;
use App\Models\OrderRow;
use App\Models\ProcessType;
use App\Models\Product;
use App\Models\WorkOrder;
use App\Models\WorkOrdersRecordTime;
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
 * Crea una lavorazione con una registrazione tempo che la copre.
 *
 * @param  array{customer: Customer, product: Product, operator: Operator, order: Order, processType: ProcessType}  $context
 */
function makeOperatorStatWorkOrder(array $context, float $rowQuantity, float $minutes, array $overrides = []): WorkOrder
{
    $orderRow = OrderRow::create([
        'order_id' => $context['order']->id,
        'product_id' => $context['product']->id,
        'quantity' => $rowQuantity,
    ]);

    $workOrder = WorkOrder::create(array_merge([
        'operator_id' => $context['operator']->id,
        'order_id' => $context['order']->id,
        'order_row_id' => $orderRow->id,
        'process_type_id' => $context['processType']->id,
        'start_at' => Carbon::parse('2026-03-02 08:00:00'),
        'end_at' => Carbon::parse('2026-03-02 10:00:00'),
        'total_minutes' => $minutes,
    ], $overrides));

    makeOperatorStatRecordTime($workOrder, [
        'start_at' => $workOrder->start_at,
        'end_at' => $workOrder->end_at,
        'total_minutes' => $minutes,
    ]);

    return $workOrder;
}

/**
 * @param  array<string, mixed>  $attributes
 */
function makeOperatorStatRecordTime(WorkOrder $workOrder, array $attributes = []): WorkOrdersRecordTime
{
    return WorkOrdersRecordTime::create(array_merge([
        'work_order_id' => $workOrder->id,
        'start_at' => Carbon::parse('2026-03-02 08:00:00'),
        'end_at' => Carbon::parse('2026-03-02 10:00:00'),
        'total_minutes' => 120,
    ], $attributes));
}

function operatorStatPeriod(): array
{
    return [Carbon::parse('2026-03-01 00:00:00'), Carbon::parse('2026-03-31 23:59:59')];
}

it('somma minuti e pezzi per operatore', function () {
    $context = makeOperatorStatContext();
    makeOperatorStatWorkOrder($context, 10, 120);
    makeOperatorStatWorkOrder($context, 10, 60, [
        'start_at' => Carbon::parse('2026-03-03 08:00:00'),
        'end_at' => Carbon::parse('2026-03-03 09:00:00'),
    ]);

    [$from, $to] = operatorStatPeriod();

    $rows = app(OperatorStatQuery::class)->aggregate(['operator_id'], $from, $to);

    expect($rows)->toHaveCount(1)
        ->and((float) $rows[0]['total_minutes'])->toBe(180.0)
        ->and((float) $rows[0]['quantity'])->toBe(20.0)
        ->and((int) $rows[0]['work_orders'])->toBe(2)
        ->and((int) $rows[0]['record_times'])->toBe(2);
});

it('conta le registrazioni tempo, non le lavorazioni, sui minuti', function () {
    $context = makeOperatorStatContext();
    $workOrder = makeOperatorStatWorkOrder($context, 10, 120);

    // Seconda sessione sulla stessa lavorazione (dopo una pausa).
    makeOperatorStatRecordTime($workOrder, [
        'start_at' => Carbon::parse('2026-03-04 08:00:00'),
        'end_at' => Carbon::parse('2026-03-04 08:30:00'),
        'total_minutes' => 30,
    ]);

    // Registrazione ancora aperta: non deve entrare nei totali.
    makeOperatorStatRecordTime($workOrder, [
        'start_at' => Carbon::parse('2026-03-05 08:00:00'),
        'end_at' => null,
        'total_minutes' => null,
    ]);

    [$from, $to] = operatorStatPeriod();
    $rows = app(OperatorStatQuery::class)->aggregate(['operator_id'], $from, $to);

    expect((float) $rows[0]['total_minutes'])->toBe(150.0)
        ->and((int) $rows[0]['record_times'])->toBe(2)
        ->and((int) $rows[0]['work_orders'])->toBe(1);
});

it('non conta due volte la quantità della riga d\'ordine quando più lavorazioni la usano', function () {
    $context = makeOperatorStatContext();
    $first = makeOperatorStatWorkOrder($context, 8, 100);

    // seconda lavorazione dello stesso operatore sulla stessa riga d'ordine
    $second = WorkOrder::create([
        'operator_id' => $context['operator']->id,
        'order_id' => $context['order']->id,
        'order_row_id' => $first->order_row_id,
        'process_type_id' => $context['processType']->id,
        'start_at' => Carbon::parse('2026-03-02 11:00:00'),
        'end_at' => Carbon::parse('2026-03-02 12:00:00'),
        'total_minutes' => 60,
    ]);

    makeOperatorStatRecordTime($second, [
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

it('esclude le registrazioni tempo non concluse', function () {
    $context = makeOperatorStatContext();
    $workOrder = makeOperatorStatWorkOrder($context, 5, 60, ['end_at' => null]);

    WorkOrdersRecordTime::query()->delete();
    makeOperatorStatRecordTime($workOrder, ['end_at' => null, 'total_minutes' => null]);

    [$from, $to] = operatorStatPeriod();

    expect(app(OperatorStatQuery::class)->aggregate(['operator_id'], $from, $to))->toBeEmpty();
});

it('include le registrazioni concluse nel periodo e scarta quelle chiuse fuori', function () {
    $context = makeOperatorStatContext();

    // Inizia prima del periodo ma si chiude dentro: entra.
    makeOperatorStatWorkOrder($context, 4, 90, [
        'start_at' => Carbon::parse('2026-02-27 22:00:00'),
        'end_at' => Carbon::parse('2026-03-01 02:00:00'),
    ]);

    // Completamente fuori dal periodo.
    makeOperatorStatWorkOrder($context, 4, 90, [
        'start_at' => Carbon::parse('2026-02-01 08:00:00'),
        'end_at' => Carbon::parse('2026-02-01 09:00:00'),
    ]);

    // Inizia nel periodo ma si chiude dopo: resta fuori.
    $workOrder = makeOperatorStatWorkOrder($context, 4, 90);
    WorkOrdersRecordTime::query()->where('work_order_id', $workOrder->id)->delete();
    makeOperatorStatRecordTime($workOrder, [
        'start_at' => Carbon::parse('2026-03-31 22:00:00'),
        'end_at' => Carbon::parse('2026-04-01 02:00:00'),
        'total_minutes' => 90,
    ]);

    [$from, $to] = operatorStatPeriod();

    $rows = app(OperatorStatQuery::class)->aggregate(['operator_id'], $from, $to);

    expect($rows)->toHaveCount(1)
        ->and((float) $rows[0]['total_minutes'])->toBe(90.0);
});

it('filtra per operatore e separa i livelli di raggruppamento', function () {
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

it('raggruppa per cliente e per ordine', function () {
    $context = makeOperatorStatContext();
    makeOperatorStatWorkOrder($context, 5, 60);

    $secondOrder = Order::create(['number' => 'OP2', 'customer_id' => $context['customer']->id]);
    $row = OrderRow::create([
        'order_id' => $secondOrder->id,
        'product_id' => $context['product']->id,
        'quantity' => 3,
    ]);
    $workOrder = WorkOrder::create([
        'operator_id' => $context['operator']->id,
        'order_id' => $secondOrder->id,
        'order_row_id' => $row->id,
        'process_type_id' => $context['processType']->id,
        'start_at' => Carbon::parse('2026-03-03 08:00:00'),
        'end_at' => Carbon::parse('2026-03-03 09:00:00'),
        'total_minutes' => 45,
    ]);
    makeOperatorStatRecordTime($workOrder, [
        'start_at' => Carbon::parse('2026-03-03 08:00:00'),
        'end_at' => Carbon::parse('2026-03-03 09:00:00'),
        'total_minutes' => 45,
    ]);

    [$from, $to] = operatorStatPeriod();
    $query = app(OperatorStatQuery::class);

    $byCustomer = $query->aggregate(['operator_id', 'customer_id'], $from, $to);
    expect($byCustomer)->toHaveCount(1)
        ->and((float) $byCustomer[0]['total_minutes'])->toBe(105.0);

    $byOrder = $query->aggregate(['operator_id', 'customer_id', 'order_id'], $from, $to);
    expect($byOrder)->toHaveCount(2);
});

it('restituisce il dettaglio delle registrazioni dentro un nodo', function () {
    $context = makeOperatorStatContext();
    $workOrder = makeOperatorStatWorkOrder($context, 10, 120);
    makeOperatorStatRecordTime($workOrder, [
        'start_at' => Carbon::parse('2026-03-04 08:00:00'),
        'end_at' => Carbon::parse('2026-03-04 09:00:00'),
        'total_minutes' => 60,
    ]);

    $other = makeOperatorStatContext('B');
    makeOperatorStatWorkOrder($other, 5, 30);

    [$from, $to] = operatorStatPeriod();

    $details = app(OperatorStatQuery::class)->details([
        'operator_id' => $context['operator']->id,
        'process_type_id' => $context['processType']->id,
    ], $from, $to);

    expect($details)->toHaveCount(2)
        ->and($details->sum(fn (array|object $row): float => (float) (is_array($row) ? $row['total_minutes'] : $row->total_minutes)))->toBe(180.0);

    $first = (object) $details->first();

    expect($first->product_code)->toBe($context['product']->code)
        ->and($first->customer_name)->toBe($context['customer']->name)
        ->and($first->order_number)->toBe($context['order']->number);
});
