<?php

namespace App\Statistics;

use Carbon\CarbonInterface;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Aggregazione minuti/pz sulle singole registrazioni tempo
 * (`work_orders_record_time`), non sulle lavorazioni intere.
 *
 * Conta solo le registrazioni concluse (`end_at` valorizzato) il cui `end_at`
 * cade nel periodo scelto: una pausa a cavallo del periodo viene quindi
 * attribuita al giorno in cui il segmento è stato chiuso.
 *
 * Due passaggi per non contare due volte la quantità: la prima query somma i
 * minuti per (dimensioni, lavorazione) — una lavorazione ha la sua quantità
 * presa dalla riga d'ordine — poi si somma al livello richiesto.
 */
class OperatorStatQuery
{
    /**
     * @param  array<int, string>  $dimensions  parte sempre da operator_id, poi le dimensioni scelte
     * @param  array<int, mixed>  $operatorIds
     * @return array<int, array<string, mixed>>
     */
    public function aggregate(array $dimensions, CarbonInterface $from, CarbonInterface $to, array $operatorIds = []): array
    {
        // Una riga per (operatore, lavorazione, ordine, riga d'ordine): la
        // quantità della riga d'ordine va contata una volta per combinazione,
        // non per registrazione né per singola lavorazione.
        $inner = DB::table('work_orders_record_time as rt')
            ->join('work_orders as wo', 'wo.id', '=', 'rt.work_order_id')
            ->whereNotNull('rt.end_at')
            ->whereBetween('rt.end_at', [$from, $to])
            ->when(! empty($operatorIds), fn ($query) => $query->whereIn('wo.operator_id', $operatorIds))
            ->groupBy([
                'wo.operator_id',
                'wo.process_type_id',
                'wo.order_id',
                'wo.order_row_id',
            ])
            ->selectRaw(
                'wo.operator_id, wo.process_type_id, wo.order_id, wo.order_row_id, '
                .'SUM(COALESCE(rt.total_minutes, 0)) as row_minutes, '
                .'COUNT(DISTINCT wo.id) as row_work_orders, '
                .'COUNT(*) as row_record_times'
            );

        $outerColumns = array_map(fn (string $dimension): string => $this->outerColumn($dimension), $dimensions);

        return DB::query()
            ->fromSub($inner, 'stat')
            ->join('order_rows', 'order_rows.id', '=', 'stat.order_row_id')
            ->join('orders', 'orders.id', '=', 'stat.order_id')
            ->groupBy($outerColumns)
            ->selectRaw(
                implode(', ', $outerColumns).', '
                .'SUM(stat.row_minutes) as total_minutes, '
                .'SUM(order_rows.quantity) as quantity, '
                .'SUM(stat.row_work_orders) as work_orders, '
                .'SUM(stat.row_record_times) as record_times'
            )
            ->get()
            ->map(fn ($row): array => (array) $row)
            ->all();
    }

    /**
     * Dettaglio delle singole registrazioni tempo dentro un nodo della tabella.
     *
     * @param  array<string, mixed>  $scope  coppie dimensione => valore (es. operator_id, process_type_id)
     * @param  array<int, mixed>  $operatorIds
     * @return Collection<int, array<string, mixed>>
     */
    public function details(array $scope, CarbonInterface $from, CarbonInterface $to, array $operatorIds = []): Collection
    {
        $query = DB::table('work_orders_record_time as rt')
            ->join('work_orders as wo', 'wo.id', '=', 'rt.work_order_id')
            ->leftJoin('orders', 'orders.id', '=', 'wo.order_id')
            ->leftJoin('order_rows', 'order_rows.id', '=', 'wo.order_row_id')
            ->leftJoin('products', 'products.id', '=', 'order_rows.product_id')
            ->leftJoin('customers', 'customers.id', '=', 'orders.customer_id')
            ->leftJoin('process_types', 'process_types.id', '=', 'wo.process_type_id')
            ->whereNotNull('rt.end_at')
            ->whereBetween('rt.end_at', [$from, $to])
            ->when(! empty($operatorIds), fn ($builder) => $builder->whereIn('wo.operator_id', $operatorIds));

        foreach ($scope as $dimension => $value) {
            if ($value === null || $value === '') {
                continue;
            }

            $query->where($this->detailColumn($dimension), $value);
        }

        return $query
            ->orderBy('rt.start_at')
            ->orderBy('rt.id')
            ->selectRaw(
                'rt.id, rt.start_at, rt.end_at, COALESCE(rt.total_minutes, 0) as total_minutes, '
                .'wo.id as work_order_id, wo.operator_id, wo.process_type_id, wo.order_id, wo.order_row_id, '
                .'process_types.description as process_type, '
                .'products.code as product_code, products.description as product_description, '
                .'orders.number as order_number, orders.date as order_date, '
                .'customers.name as customer_name, '
                .'order_rows.quantity as quantity'
            )
            ->get();
    }

    /**
     * Colonna di `work_orders`/tabelle collegate per una dimensione.
     */
    protected function outerColumn(string $dimension): string
    {
        return match ($dimension) {
            'operator_id' => 'stat.operator_id',
            'process_type_id' => 'stat.process_type_id',
            'order_id' => 'stat.order_id',
            'product_id' => 'order_rows.product_id',
            'customer_id' => 'orders.customer_id',
            default => 'stat.'.$dimension,
        };
    }

    /**
     * Colonna per il filtro di dettaglio (tabelle già in join nella query dettagli).
     */
    protected function detailColumn(string $dimension): string
    {
        return match ($dimension) {
            'operator_id' => 'wo.operator_id',
            'process_type_id' => 'wo.process_type_id',
            'order_id' => 'wo.order_id',
            'product_id' => 'order_rows.product_id',
            'customer_id' => 'orders.customer_id',
            default => 'wo.'.$dimension,
        };
    }
}
