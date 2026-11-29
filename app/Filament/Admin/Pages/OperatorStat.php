<?php

namespace App\Filament\Admin\Pages;

use App\Exports\OperatorStatExport;
use App\Models\Operator;
use App\Models\ProcessType;
use App\Models\Product;
use App\Statistics\OperatorStatQuery;
use BackedEnum;
use BezhanSalleh\FilamentShield\Traits\HasPageShield;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Toggle;
use Filament\Pages\Page;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Maatwebsite\Excel\Facades\Excel;
use Malzariey\FilamentDaterangepickerFilter\Fields\DateRangePicker;
use UnitEnum;

/**
 * Statistica per operatore: minuti, media a pezzo, numero lavorazioni e
 * prodotti su cui ha lavorato, nel periodo scelto dall'utente.
 *
 * Conta solo le lavorazioni concluse (`end_at` valorizzato) che si
 * sovrappongono al periodo selezionato.
 */
class OperatorStat extends Page implements HasTable
{
    use HasPageShield;
    use InteractsWithTable;

    protected string $view = 'filament.pages.operator-stat';

    protected static string|UnitEnum|null $navigationGroup = 'Statistiche';

    protected static ?int $navigationSort = 1;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedUserGroup;

    public static ?string $title = 'Statistiche Operatori';

    public ?array $data = [];

    public function mount(): void
    {
        $this->form->fill([
            'period' => now()->startOfMonth()->format('d/m/Y').' - '.now()->format('d/m/Y'),
            'operators' => [],
            'showProducts' => true,
        ]);
    }

    public function form(Schema $schema): Schema
    {
        return $schema->statePath('data')
            ->components([
                Section::make('Periodo e filtri')
                    ->columns(3)
                    ->schema([
                        DateRangePicker::make('period')
                            ->label('Periodo lavorazioni')
                            ->required()
                            ->live(),
                        Select::make('operators')->label('Operatori')
                            ->multiple()
                            ->options(fn (): array => Operator::query()->orderBy('name')->pluck('name', 'id')->all())
                            ->searchable()
                            ->preload()
                            ->live(),
                        Toggle::make('showProducts')->label('Dettaglio prodotti')
                            ->live(),
                    ]),
            ]);
    }

    public function updatedData(): void
    {
        $this->resetTable();
    }

    public function table(Table $table): Table
    {
        return $table
            ->records(fn (): Collection => $this->buildRecords())
            ->columns([
                TextColumn::make('label')->label('Operatore / Lavorazione / Prodotto'),
                TextColumn::make('work_orders')->label('Lavorazioni')->numeric(),
                TextColumn::make('total_minutes')->label('Totale minuti')->numeric(decimalPlaces: 2),
                TextColumn::make('quantity')->label('Pezzi')->numeric(),
                TextColumn::make('avg_minutes')->label('Media minuti / pz')->numeric(decimalPlaces: 2),
                TextColumn::make('avg_hm')->label('Media / pz [h:m:s]'),
            ])
            ->recordClasses(fn (array $record): string => 'row-group-lvl-'.$record['lvl'])
            ->paginated(false)
            ->emptyStateHeading('Nessuna lavorazione conclusa nel periodo')
            ->toolbarActions([
                Action::make('exportExcel')
                    ->label('Esporta Statistica')
                    ->icon(Heroicon::ArrowDownTray)
                    ->action(function () {
                        $date = Carbon::now();
                        $exportName = 'Stats_'.$date->format('Ymd').'_'.$date->format('Hmi').'.xlsx';

                        return Excel::download(new OperatorStatExport($this->buildRecords()->all()), $exportName);
                    }),
            ]);
    }

    /**
     * Righe gerarchiche: operatore -> lavorazione -> prodotto.
     *
     * Minuti e pezzi sono esatti a ogni livello perché la query conta la
     * riga d'ordine una sola volta per il livello richiesto.
     */
    protected function buildRecords(): Collection
    {
        [$from, $to] = $this->period();

        if ($from === null || $to === null) {
            return collect();
        }

        $query = app(OperatorStatQuery::class);
        $operatorIds = array_filter((array) ($this->data['operators'] ?? []));
        $withProducts = (bool) ($this->data['showProducts'] ?? true);

        $operators = $query->aggregate(['operator_id'], $from, $to, $operatorIds);
        $processes = $query->aggregate(['operator_id', 'process_type_id'], $from, $to, $operatorIds);
        $products = $withProducts
            ? $query->aggregate(['operator_id', 'process_type_id', 'product_id'], $from, $to, $operatorIds)
            : [];

        $operatorNames = Operator::query()->pluck('name', 'id')->all();
        $processNames = ProcessType::query()->pluck('description', 'id')->all();
        $productCodes = Product::query()->pluck('code', 'id')->all();

        $processesByOperator = collect($processes)->groupBy('operator_id');
        $productsByProcess = collect($products)->groupBy(
            fn (array $row): string => $row['operator_id'].'|'.$row['process_type_id']
        );

        $rows = [];

        foreach (collect($operators)->sortBy(fn (array $row): string => $operatorNames[$row['operator_id']] ?? '') as $operator) {
            $operatorKey = 'op.'.$operator['operator_id'];
            $rows[$operatorKey] = $this->reportRow($operator, 1, $operatorKey, $operatorNames[$operator['operator_id']] ?? '—');

            $operatorProcesses = $processesByOperator->get($operator['operator_id'], collect())
                ->sortBy(fn (array $row): string => $processNames[$row['process_type_id']] ?? '');

            foreach ($operatorProcesses as $process) {
                $processKey = $operatorKey.'|proc.'.$process['process_type_id'];
                $rows[$processKey] = $this->reportRow($process, 2, $processKey, $processNames[$process['process_type_id']] ?? '—');

                $processProducts = $productsByProcess
                    ->get($operator['operator_id'].'|'.$process['process_type_id'], collect())
                    ->sortBy(fn (array $row): string => $productCodes[$row['product_id']] ?? '');

                foreach ($processProducts as $product) {
                    $productKey = $processKey.'|prd.'.$product['product_id'];
                    $rows[$productKey] = $this->reportRow($product, 3, $productKey, $productCodes[$product['product_id']] ?? '—');
                }
            }
        }

        return collect($rows);
    }

    /**
     * @param  array<string, mixed>  $row
     * @return array<string, mixed>
     */
    protected function reportRow(array $row, int $level, string $key, string $label): array
    {
        $minutes = (float) ($row['total_minutes'] ?? 0);
        $quantity = (float) ($row['quantity'] ?? 0);
        $avg = $quantity > 0 ? $minutes / $quantity : 0.0;

        return [
            'key' => $key,
            'lvl' => $level,
            'label' => str_repeat('— ', $level - 1).$label,
            'work_orders' => (int) ($row['work_orders'] ?? 0),
            'total_minutes' => round($minutes, 2),
            'quantity' => round($quantity, 2),
            'avg_minutes' => round($avg, 2),
            'avg_hm' => $avg > 0 ? $this->hm($avg) : '',
        ];
    }

    /**
     * @return array{0: Carbon|null, 1: Carbon|null}
     */
    protected function period(): array
    {
        $period = (string) ($this->data['period'] ?? '');

        if (! str_contains($period, ' - ')) {
            return [null, null];
        }

        [$from, $to] = explode(' - ', $period, 2);

        try {
            return [
                Carbon::createFromFormat('d/m/Y', trim($from))->startOfDay(),
                Carbon::createFromFormat('d/m/Y', trim($to))->endOfDay(),
            ];
        } catch (\Throwable) {
            return [null, null];
        }
    }

    protected function hm(float $minutes): string
    {
        $seconds = (int) round($minutes * 60);

        return sprintf('%02d:%02d:%02d', intdiv($seconds, 3600), intdiv($seconds % 3600, 60), $seconds % 60);
    }
}
