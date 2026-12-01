<?php

namespace App\Livewire\OrderStat;

use App\Exports\StatsExport;
use App\Filament\Resources\WorkOrders\WorkOrderResource;
use App\Models\Customer;
use App\Models\Operator;
use App\Models\Order;
use App\Models\ProcessType;
use App\Models\Product;
use App\Statistics\OperatorStatDimensions;
use App\Statistics\OrderStatState;
use App\Statistics\WorkOrderStatsQuery;
use Carbon\Carbon;
use Filament\Actions\Action;
use Filament\Actions\Concerns\InteractsWithActions;
use Filament\Actions\Contracts\HasActions;
use Filament\Schemas\Concerns\InteractsWithSchemas;
use Filament\Schemas\Contracts\HasSchemas;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Enums\FiltersLayout;
use Filament\Tables\Table;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Collection;
use Livewire\Component;
use Maatwebsite\Excel\Facades\Excel;

class StatTable extends Component implements HasActions, HasSchemas, HasTable
{
    use InteractsWithActions;
    use InteractsWithSchemas;
    use InteractsWithTable;

    private $records;

    private $columns;

    /**
     * Colonne ordinate in modo inverso (id decrescente) nell'ordinamento delle righe.
     *
     * @var array<int, string>
     */
    private const ORDER_DESC_COLUMNS = ['order_id'];

    protected $listeners = [
        'tableRefresh' => '$refresh',
    ];

    public function table(Table $table): Table
    {
        $dimensions = OrderStatState::dimensions();

        $records = $this->_buildRecords($dimensions);
        $columns = $this->_buildColumns($dimensions);
        $this->records = $records;
        $this->columns = $columns;

        $table
            ->records(fn (): Collection => $records)
            ->recordClasses(fn ($record) => match ($record['lvl']) {
                1 => 'row-group-lvl-1',
                2 => 'row-group-lvl-2',
                3 => 'row-group-lvl-3',
                4 => 'row-group-lvl-4',
                5 => 'row-group-lvl-5',
                default => 'row-group-lvl-99',
            })
            ->columns($columns)
            ->deferColumnManager(false)
            ->filters([
            ], layout: FiltersLayout::Modal)->filtersTriggerAction(
                fn (Action $action) => $action
                    ->button()
                    ->slideOver()
                    ->label(__('Filter')),
            )
            ->deferFilters(false)
            ->headerActions([
            ])
            ->recordActions([
            ])
            ->toolbarActions([
                Action::make('exportExcel')
                    ->label('Esporta Statistica')
                    ->icon(Heroicon::ArrowDownTray)
                    ->action(function () {
                        $date = Carbon::now();
                        $exportName = 'OrderStat_'.$date->format('Ymd').'_'.$date->format('Hmi').'.xlsx';

                        return Excel::download(
                            new StatsExport(
                                $this->records->all(),
                                $this->_dimensionsForExport(),
                                $this->_filterDescription(),
                            ),
                            $exportName,
                        );
                    }),
            ]);

        return $table;
    }

    public function render(): View
    {
        return view('livewire.order-stat.stat-table');
    }

    protected function _buildRecords($originalGroupColumns): Collection
    {
        $groupColumns = $originalGroupColumns;
        $records = [];
        while (count($groupColumns) > 0) {
            $records = array_merge($records, $this->_recordGroupBuilder($groupColumns, $originalGroupColumns));
            $groupColumns = array_slice($groupColumns, 0, -1);
        }

        // Sort keys are grouped by column string, so integer ids sort as text:
        // build the key mapping them to an ordered list (reverse when requested).
        $sortKeys = [];
        foreach ($originalGroupColumns as $column) {
            $sortKeys[$column] = $this->_sortKeyMap($column);
        }

        $data = collect($records)->sortBy(function (array $record) use ($originalGroupColumns, $sortKeys): array {
            $key = [];

            foreach ($originalGroupColumns as $column) {
                $value = $record[$column] ?? null;

                // Dimensione assente = riga di un livello superiore: deve
                // stare PRIMA dei propri figli, non dopo.
                if ($value === null) {
                    $key[] = PHP_INT_MIN;

                    continue;
                }

                if (in_array($column, self::ORDER_DESC_COLUMNS, true)) {
                    // Negated position: lowest key first = highest id first.
                    $key[] = -1 * ($sortKeys[$column][$value] ?? 0);

                    continue;
                }

                $key[] = (int) ($sortKeys[$column][$value] ?? 0);
            }

            $key[] = $record['lvl'];

            return $key;
        });

        $data_reverse = $data->reverse();
        $last_level = '';
        $avg_minutes = 0;

        $total_avg_minutes = [];
        for ($i = count($originalGroupColumns); $i > 0; $i--) {
            $total_avg_minutes[$i] = 0;
        }
        foreach ($data_reverse as $pos => $row) {
            // if($row['lvl'] != $last_level){
            //     if (!array_key_exists($row['lvl'], $total_avg_minutes)){
            //         $total_avg_minutes[$row['lvl']] = 0;
            //     }
            //     if (intval($last_level)> intval($row['lvl'])){
            //         $total_avg_minutes[$row['lvl']] += $total_avg_minutes[$last_level];
            //         $total_avg_minutes[$last_level] = 0;
            //     }
            //     $last_level = $row['lvl'];
            // }
            if ($row['lvl'] == 99) {
                $avg_minutes = round($row['total_minutes'] / $row['quantity'], 2);
                $row['avg_minutes'] = $avg_minutes;
                for ($i = count($originalGroupColumns); $i > 0; $i--) {
                    $total_avg_minutes[$i] += $avg_minutes;
                }
            } else {
                // dd($total_avg_minutes);
                $row['avg_minutes'] = $total_avg_minutes[$row['lvl']];
                $total_avg_minutes[$row['lvl']] = 0;
            }
            $data_reverse[$pos] = $row;
        }

        // dd($data_reverse);
        return $data_reverse->reverse();
    }

    protected function _recordGroupBuilder($groupColumns, $originalGroupColumns): array
    {
        return app(WorkOrderStatsQuery::class)->aggregate(
            columns: $groupColumns,
            originalGroupColumns: $originalGroupColumns,
            filters: OrderStatState::filters(),
            period: OrderStatState::period(),
        );
    }

    /**
     * Mappa valore -> posizione per un ordinamento naturale dei valori della colonna.
     *
     * @return array<int|string, int>
     */
    protected function _sortKeyMap(string $column): array
    {
        return match ($column) {
            'order_id' => Order::query()->orderBy('number')->pluck('id')->flip()->map(fn (int $i): int => $i + 1)->all(),
            'customer_id' => Customer::query()->orderBy('name')->pluck('id')->flip()->map(fn (int $i): int => $i + 1)->all(),
            'product_id' => Product::query()->orderBy('code')->pluck('id')->flip()->map(fn (int $i): int => $i + 1)->all(),
            'operator_id' => Operator::query()->orderBy('name')->pluck('id')->flip()->map(fn (int $i): int => $i + 1)->all(),
            'process_type_id' => ProcessType::query()->orderBy('description')->pluck('id')->flip()->map(fn (int $i): int => $i + 1)->all(),
            default => [],
        };
    }

    /**
     * Colonne: un livello per ogni dimensione scelta, con il testo solo nella
     * colonna del proprio livello (le righe dei padri restano vuote nelle
     * colonne dei figli, così l'annidamento si legge come un albero).
     *
     * @param  array<int, string>  $dimensions
     * @return array<int, TextColumn>
     */
    protected function _buildColumns(array $dimensions): array
    {
        $columns = [];

        // Titoli caricati una volta per dimensione (non una query per cella).
        $titles = [];
        foreach ($dimensions as $dimension) {
            $titles[$dimension] = OperatorStatDimensions::titles($dimension);
        }

        foreach ($dimensions as $index => $dimension) {
            $columns[] = TextColumn::make($dimension)
                ->label(OperatorStatDimensions::label($dimension))
                ->state(fn (array $record): string => $this->_cellText($record, $dimension, $index, $titles))
                ->url(fn (array $record): ?string => $this->_cellText($record, $dimension, $index, $titles) !== ''
                    ? $this->_workOrdersUrl($record)
                    : null);
        }

        $columns[] = TextColumn::make('quantity')->label('Qta')
            ->numeric()
            ->state(fn (array $record): string => $record['quantity'] > 0 ? (string) $record['quantity'] : '');

        $columns[] = TextColumn::make('total_minutes')->label('Totale Minuti')
            ->numeric(decimalPlaces: 2)
            ->state(fn (array $record): string => $record['total_minutes'] > 0 ? (string) round($record['total_minutes'], 2) : '');

        $columns[] = TextColumn::make('avg_minutes')->label('Media Minuti / Pz')
            ->numeric(decimalPlaces: 2)
            ->state(fn (array $record): string => $record['avg_minutes'] > 0 ? (string) round($record['avg_minutes'], 2) : '')
            ->toggleable(isToggledHiddenByDefault: true);

        $columns[] = TextColumn::make('avg_minutes_trsl')->label('Media / Pz [h:m:s]')
            ->state(fn (array $record): string => $record['avg_minutes'] > 0 ? $this->_hm((float) $record['avg_minutes']) : '');

        return $columns;
    }

    /**
     * Testo della cella: solo la riga del livello `$index + 1` mostra il
     * valore della propria dimensione, le altre restano vuote.
     *
     * @param  array<string, mixed>  $record
     * @param  array<string, array<int|string, int>>  $sortKeys
     */
    protected function _cellText(array $record, string $dimension, int $index, array $titles): string
    {
        if ($this->_displayLevel($record) !== $index + 1) {
            return '';
        }

        $value = $record[$dimension] ?? null;

        return $value === null ? '' : (string) ($titles[$dimension][$value] ?? '');
    }

    /**
     * Livello da mostrare: la foglia arriva dalla query come 99, ma è l'ultimo
     * livello del raggruppamento scelto.
     *
     * @param  array<string, mixed>  $record
     */
    protected function _displayLevel(array $record): int
    {
        $lvl = (int) ($record['lvl'] ?? 0);

        return $lvl === 99 ? count(OrderStatState::dimensions()) : $lvl;
    }

    /**
     * Link alle lavorazioni filtrate sul nodo (come i link delle colonne
     * storiche, ma costruito in un punto solo).
     *
     * @param  array<string, mixed>  $record
     */
    protected function _workOrdersUrl(array $record): string
    {
        return WorkOrderResource::getUrl(
            'index',
            [
                'filters' => [
                    'customer' => ['value' => $record['customer_id'] ?? null],
                    'operator' => ['value' => $record['operator_id'] ?? null],
                    'product' => ['value' => $record['product_id'] ?? null],
                    'process_type_id' => ['value' => $record['process_type_id'] ?? null],
                    'order' => ['value' => $record['order_id'] ?? null],
                ],
            ],
            panel: 'app',
        );
    }

    /**
     * Dimensioni effettive del raggruppamento (select o repeater).
     *
     * @return array<int, string>
     */
    protected function _dimensionsForExport(): array
    {
        return OrderStatState::dimensions();
    }

    /**
     * Riga 1 dell'export: filtro applicato alla statistica.
     */
    public function exportFilterDescription(): string
    {
        return $this->_filterDescription();
    }

    /**
     * Riga 1 dell'export: filtro applicato alla statistica.
     */
    protected function _filterDescription(): string
    {
        $filters = OrderStatState::filters();

        $parts = [
            'Lavorazioni concluse '.$this->_periodText(OrderStatState::periodString()),
            'Clienti: '.$this->_listText(Customer::query()->whereIn('id', (array) $filters['customers'])->orderBy('name')->pluck('name')->all()),
            'Prodotti: '.$this->_listText(Product::query()->whereIn('id', (array) $filters['products'])->orderBy('code')->pluck('code')->all()),
            'Operatori: '.$this->_listText(Operator::query()->whereIn('id', (array) $filters['operators'])->orderBy('name')->pluck('name')->all()),
            'Raggruppamento: '.implode(' -> ', array_map(
                [OperatorStatDimensions::class, 'label'],
                OrderStatState::dimensions(),
            )),
        ];

        return implode('  |  ', $parts);
    }

    protected function _periodText(?string $period): string
    {
        $period = trim((string) $period);

        if (! str_contains($period, ' - ')) {
            return 'in tutte le date';
        }

        [$from, $to] = explode(' - ', $period, 2);

        return 'dal '.trim($from).' al '.trim($to);
    }

    /**
     * @param  array<int, string>  $labels
     */
    protected function _listText(array $labels): string
    {
        if ($labels === []) {
            return 'tutti';
        }

        if (count($labels) === 1) {
            return $labels[0];
        }

        $last = array_pop($labels);

        return implode(', ', $labels).' e '.$last;
    }

    protected function _hm(float $minutes): string
    {
        $seconds = (int) round($minutes * 60);

        return sprintf('%02d:%02d:%02d', intdiv($seconds, 3600), intdiv($seconds % 3600, 60), $seconds % 60);
    }
}
