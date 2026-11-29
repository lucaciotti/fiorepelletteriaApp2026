<?php

namespace App\Statistics;

use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;

/**
 * Aggregazione minuti/pz per operatore sulle lavorazioni concluse nel periodo.
 *
 * Gira in due passaggi per non contare due volte la quantità: prima somma i
 * minuti per (operatore[, lavorazione], riga d'ordine) — una riga d'ordine è
 * un prodotto da produrre, quindi la sua quantità va contata una sola volta
 * per cella — poi aggrega al livello richiesto sommando quantità e minuti.
 */
class OperatorStatQuery
{
    /**
     * @param  array<int, string>  $columns  sottoinsieme di operator_id, process_type_id, product_id
     * @param  array<int, mixed>  $operatorIds
     * @return array<int, array<string, mixed>>
     */
    public function aggregate(array $columns, CarbonInterface $from, CarbonInterface $to, array $operatorIds = []): array
    {
        $innerColumns = array_values(array_filter(
            $columns,
            fn (string $column): bool => $column !== 'product_id'
        ));

        $innerSelect = array_map(fn (string $column): string => 'work_orders.'.$column, $innerColumns);

        $inner = DB::table('work_orders')
            ->whereNotNull('work_orders.end_at')
            ->where('work_orders.start_at', '<=', $to)
            ->where('work_orders.end_at', '>=', $from)
            ->when(! empty($operatorIds), fn ($query) => $query->whereIn('work_orders.operator_id', $operatorIds))
            ->groupBy([...$innerSelect, 'work_orders.order_row_id'])
            ->selectRaw(implode(', ', $innerSelect).', work_orders.order_row_id as order_row_id, '
                .'SUM(work_orders.total_minutes) as row_minutes, COUNT(*) as row_work_orders');

        $outerColumns = array_map(
            fn (string $column): string => $column === 'product_id' ? 'order_rows.product_id' : 'stat.'.$column,
            $columns
        );

        return DB::query()
            ->fromSub($inner, 'stat')
            ->join('order_rows', 'order_rows.id', '=', 'stat.order_row_id')
            ->groupBy($outerColumns)
            ->selectRaw(implode(', ', $outerColumns).', '
                .'SUM(stat.row_minutes) as total_minutes, '
                .'SUM(order_rows.quantity) as quantity, '
                .'SUM(stat.row_work_orders) as work_orders')
            ->get()
            ->map(fn ($row): array => (array) $row)
            ->all();
    }
}
