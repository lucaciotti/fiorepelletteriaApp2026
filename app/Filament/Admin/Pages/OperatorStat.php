<?php

namespace App\Filament\Admin\Pages;

use App\Exports\OperatorStatDetailsExport;
use App\Exports\OperatorStatExport;
use App\Models\Operator;
use App\Statistics\OperatorStatDimensions;
use App\Statistics\OperatorStatQuery;
use App\Statistics\OperatorStatState;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Toggle;
use Filament\Pages\Page;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Filament\Support\Enums\Width;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Maatwebsite\Excel\Facades\Excel;
use Malzariey\FilamentDaterangepickerFilter\Fields\DateRangePicker;
use UnitEnum;

/**
 * Statistica per operatore: minuti, media a pezzo, numero lavorazioni e
 * prodotti su cui ha lavorato, nel periodo scelto dall'utente.
 *
 * Conta le singole registrazioni tempo (`work_orders_record_time`) concluse
 * dentro il periodo, non le lavorazioni intere: i minuti sono quindi quelli
 * effettivamente registrati nel range selezionato.
 *
 * Il raggruppamento parte sempre dall'operatore; i livelli successivi sono
 * scelti dall'utente (lavorazione, prodotto, ordine, cliente) e possono
 * essere riordinati trascinandoli.
 */
class OperatorStat extends Page implements HasTable
{
    use InteractsWithTable;

    protected string $view = 'filament.pages.operator-stat';

    protected static string|UnitEnum|null $navigationGroup = 'Statistiche';

    protected static ?int $navigationSort = 1;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedUserGroup;

    public static ?string $title = 'Statistiche Operatori';

    protected ?string $subheading = 'Tutte le lavorazioni concluse. (I tempi fanno riferimento al dettaglio "Registro tempi delle lavorazioni")';

    public function getPageClasses(): array
    {
        return ['fi-order-stat-page'];
    }

    public ?array $data = [];

    /**
     * Nodo della tabella di cui mostrare il dettaglio (null = nessuna modale).
     *
     * @var array<string, mixed>|null
     */
    public ?array $detailScope = null;

    public function mount(): void
    {
        $this->data = [
            'period' => OperatorStatState::defaultPeriod(),
            'operators' => [],
            'groupType' => OperatorStatDimensions::defaultGroupType(),
            'advanced' => false,
            'groupBy' => [['dimension' => 'process_type_id']],
        ];
    }

    public function form(Schema $schema): Schema
    {
        return $schema->statePath('data')->columns(2)
            ->components([
                Section::make('Raggruppamento')
                    ->columns(1)
                    ->schema([
                        Select::make('groupType')
                            ->hiddenLabel()
                            ->options(OperatorStatDimensions::groupTypeOptions())
                            ->live()
                            ->visible(fn (Get $get): bool => ! $get('advanced'))
                            ->helperText('Il raggruppamento parte sempre dall\'operatore.'),
                        Toggle::make('advanced')
                            ->label('Raggruppamento avanzato')
                            ->helperText('Scegli liberamente i livelli; l\'operatore resta sempre il primo.')
                            ->live()
                            ->columnSpanFull(),
                        Repeater::make('groupBy')
                            ->hiddenLabel()
                            ->schema([
                                Select::make('dimension')
                                    ->hiddenLabel()
                                    ->options(OperatorStatDimensions::advancedOptions())
                                    ->required(),
                            ])
                            ->reorderable()
                            ->addActionLabel('Aggiungi livello')
                            ->defaultItems(1)
                            ->live()
                            ->visible(fn (Get $get): bool => (bool) $get('advanced')),
                    ]),
                Section::make('Filtri')
                    ->columns(2)
                    ->schema([
                        DateRangePicker::make('period')
                            ->label('Filtro Registro tempi lavorazione')
                            ->placeholder('Tutte le registrazioni concluse')
                            ->live(),
                        Select::make('operators')
                            ->label('Operatori')
                            ->multiple()
                            ->options(fn (): array => Operator::query()->orderBy('name')->pluck('name', 'id')->all())
                            ->searchable()
                            ->preload()
                            ->live(),
                    ]),
            ]);
    }

    public function updatedData(): void
    {
        $this->data['operators'] = array_map('strval', array_values(array_filter((array) ($this->data['operators'] ?? []))));

        $this->resetTable();
    }

    public function table(Table $table): Table
    {
        return $table
            ->records(fn (): Collection => $this->buildRecords())
            ->columns($this->buildColumns())
            ->recordClasses(fn (array $record): string => 'row-group-lvl-'.$record['lvl'])
            ->paginated(false)
            ->emptyStateHeading('Nessuna registrazione tempo nel periodo')
            ->toolbarActions([
                Action::make('exportExcel')
                    ->label('Esporta Statistica')
                    ->icon(Heroicon::ArrowDownTray)
                    ->action(function () {
                        $date = Carbon::now();
                        $exportName = 'OperatorStat_'.$date->format('Ymd').'_'.$date->format('Hmi').'.xlsx';

                        $dimensions = $this->dimensions();

                        return Excel::download(
                            new OperatorStatExport(
                                $this->buildRecords()->all(),
                                $dimensions,
                                array_map([OperatorStatDimensions::class, 'label'], array_combine($dimensions, $dimensions)),
                                $this->filterDescription($dimensions),
                            ),
                            $exportName,
                        );
                    }),
            ]);
    }

    /**
     * Modale con il dettaglio delle registrazioni tempo del nodo cliccato.
     */
    public function showDetails(string $key): void
    {
        $record = $this->buildRecords()->get($key);

        if (! $record) {
            return;
        }

        // Le righe-aggregato dei livelli superiori non hanno minuti propri: il
        // dettaglio si apre solo sulle righe "madre" (quelle con i minuti).
        if (($record['total_minutes'] ?? 0) <= 0 && ($record['record_times'] ?? 0) <= 0) {
            return;
        }

        $this->detailScope = [
            'label' => $record['path'],
            'scope' => collect($record['scope'])->filter()->all(),
        ];

        $this->mountAction('timeDetails');
    }

    public function timeDetailsAction(): Action
    {
        return Action::make('timeDetails')
            ->label(fn (): string => (string) ($this->detailScope['label'] ?? 'Dettaglio registrazioni tempo'))
            ->modalHeading(fn (): string => (string) ($this->detailScope['label'] ?? 'Dettaglio registrazioni tempo'))
            ->modalDescription('Registrazioni del registro tempi che compongono il raggruppamento selezionato.')
            ->modalSubmitAction(false)
            ->modalCancelActionLabel('Chiudi')
            ->modalWidth(Width::SevenExtraLarge)
            ->extraModalFooterActions([
                Action::make('exportDetails')
                    ->label('Esporta Excel')
                    ->icon(Heroicon::ArrowDownTray)
                    ->action(function (): mixed {
                        $detail = $this->detailData();

                        return Excel::download(
                            new OperatorStatDetailsExport(
                                $detail['records']->all(),
                                $this->detailDescription(),
                                $detail['totalMinutes'],
                                $detail['totalQuantity'],
                            ),
                            'OperatorStatDettaglio_'.now()->format('Ymd_Hi').'.xlsx',
                        );
                    }),
            ])
            ->modalContent(function (): View {
                return view('filament.pages.operator-stat-details', $this->detailData());
            })
            ->action(function (): void {
                // La modale è sola lettura: nessun submit.
                $this->unmountAction();
            });
    }

    /**
     * Righe della modale di dettaglio, con i totali. Usato sia dalla modale
     * sia dall'export Excel, così i due mostrano gli stessi numeri.
     *
     * @return array{records: Collection<int, array<string, mixed>>, totalMinutes: float, totalQuantity: float}
     */
    public function detailData(): array
    {
        [$from, $to] = OperatorStatState::periodBounds($this->data['period'] ?? null);

        if ($from === null || $to === null) {
            return ['records' => collect(), 'totalMinutes' => 0.0, 'totalQuantity' => 0.0];
        }

        $rows = app(OperatorStatQuery::class)->details(
            $this->detailScope['scope'] ?? [],
            $from,
            $to,
            $this->operatorIds(),
        );

        return [
            'records' => $rows->map(fn (object $row): array => $this->detailRow($row)),
            'totalMinutes' => round((float) $rows->sum(fn (object $row): float => (float) $row->total_minutes), 2),
            'totalQuantity' => round((float) $rows->sum(fn (object $row): float => (float) $row->quantity), 2),
        ];
    }

    /**
     * Riga 1 dell'export di dettaglio: nodo + filtro della statistica.
     */
    public function detailDescription(): string
    {
        $label = (string) ($this->detailScope['label'] ?? 'Dettaglio registrazioni tempo');

        return $label.'  |  '.$this->filterDescription($this->dimensions());
    }

    /**
     * Colonne della tabella: un livello per ogni dimensione scelta.
     *
     * @return array<int, TextColumn>
     */
    protected function buildColumns(): array
    {
        $columns = [];

        foreach ($this->dimensions() as $index => $dimension) {
            // Ogni riga mostra il nome solo nella colonna del proprio livello:
            // così l'annidamento si legge come un albero e non come valori
            // ripetuti.
            $column = TextColumn::make($dimension)
                ->label(OperatorStatDimensions::label($dimension))
                ->state(fn (array $record): string => $record['lvl'] === $index + 1
                    ? (string) ($record['titles'][$dimension] ?? '')
                    : '')
                ->extraCellAttributes(fn (array $record): array => $record['lvl'] === $index + 1
                    ? ['class' => 'fi-ta-col-clickable cursor-pointer']
                    : [])
                // Solo le righe "madre" sono cliccabili.
                ->disabledClick(fn (array $record): bool => $record['lvl'] !== $index + 1)
                ->action(function (array $record): mixed {
                    $this->showDetails((string) $record['key']);

                    return null;
                });

            if ($index === 0) {
                $column->extraHeaderAttributes(['class' => 'fi-ta-header-operator']);
            }

            $columns[] = $column;
        }

        $columns[] = TextColumn::make('record_times')
            ->label('Registrazioni')
            ->numeric()
            ->state(fn (array $record): string => $record['record_times'] > 0 ? (string) $record['record_times'] : '');

        $columns[] = TextColumn::make('total_minutes')
            ->label('Totale Minuti')
            ->numeric(decimalPlaces: 2)
            ->state(fn (array $record): string => $record['total_minutes'] > 0 ? (string) round($record['total_minutes'], 2) : '');

        $columns[] = TextColumn::make('quantity')
            ->label('Pezzi')
            ->numeric()
            ->state(fn (array $record): string => $record['quantity'] > 0 ? (string) $record['quantity'] : '');

        $columns[] = TextColumn::make('avg_minutes')
            ->label('Media minuti / pz')
            ->numeric(decimalPlaces: 2)
            ->state(fn (array $record): string => $record['avg_minutes'] > 0 ? (string) round($record['avg_minutes'], 2) : '');

        $columns[] = TextColumn::make('avg_hm')
            ->label('Media / pz [h:m:s]');

        return $columns;
    }

    /**
     * Righe gerarchiche: operatore -> livelli scelti dall'utente.
     *
     * Ogni riga porta le proprie dimensioni (per filtrare il dettaglio) e i
     * testi già risolti, così le colonne non fanno query aggiuntive.
     */
    protected function buildRecords(): Collection
    {
        $dimensions = $this->dimensions();
        [$from, $to] = OperatorStatState::periodBounds($this->data['period'] ?? null);

        if ($from === null || $to === null) {
            return collect();
        }

        $query = app(OperatorStatQuery::class);
        $operatorIds = $this->operatorIds();

        // Una query per ogni livello: i totali restano esatti perché ogni
        // livello aggrega direttamente le registrazioni, non i figli.
        $levels = [];

        for ($depth = count($dimensions); $depth >= 1; $depth--) {
            $levels[$depth] = $query->aggregate(
                array_slice($dimensions, 0, $depth),
                $from,
                $to,
                $operatorIds,
            );
        }

        $titles = [];
        foreach ($dimensions as $dimension) {
            $titles[$dimension] = OperatorStatDimensions::titles($dimension);
        }

        $rows = [];

        for ($depth = 1; $depth <= count($dimensions); $depth++) {
            $depthDimensions = array_slice($dimensions, 0, $depth);

            $levelRows = collect($levels[$depth])
                ->sortBy(fn (array $row): array => array_map(
                    fn (string $dimension): int => $this->sortKey($dimension, $row, $titles),
                    $depthDimensions
                ))
                ->values();

            foreach ($levelRows as $row) {
                $keyParts = [];
                $names = [];
                $scope = [];
                $rowTitles = [];

                foreach ($depthDimensions as $dimension) {
                    $value = $row[$dimension] ?? null;
                    $keyParts[] = $dimension.'.'.$value;
                    $names[] = (string) ($titles[$dimension][$value] ?? '—');
                    $rowTitles[$dimension] = (string) ($titles[$dimension][$value] ?? '—');
                    $scope[$dimension] = $value;
                }

                $key = implode('|', $keyParts);
                $average = $this->average($row);

                $rows[$key] = [
                    'key' => $key,
                    'lvl' => $depth,
                    'path' => implode(' › ', $names),
                    'scope' => $scope,
                    'titles' => $rowTitles,
                    'record_times' => (int) ($row['record_times'] ?? 0),
                    'work_orders' => (int) ($row['work_orders'] ?? 0),
                    'total_minutes' => round((float) ($row['total_minutes'] ?? 0), 2),
                    'quantity' => round((float) ($row['quantity'] ?? 0), 2),
                    'avg_minutes' => $average,
                    'avg_hm' => $this->hm($average),
                ];
            }
        }

        // Ordinamento finale: i livelli scendono, i fratelli seguono l'ordine
        // naturale dei valori (e restano annidati sotto il padre).
        return collect($rows)->sortBy(function (array $row) use ($dimensions, $titles): array {
            $key = [];

            foreach ($dimensions as $dimension) {
                // -1 mette il padre prima dei figli: i livelli mancanti non
                // devono spingere in fondo i livelli superiori.
                $key[] = isset($row['scope'][$dimension])
                    ? $this->sortKey($dimension, $row['scope'], $titles)
                    : -1;
            }

            $key[] = $row['lvl'];

            return $key;
        });
    }

    /**
     * Chiave di ordinamento naturale per una dimensione.
     *
     * @param  array<string, mixed>  $row
     * @param  array<string, array<int|string, string>>  $titles
     */
    protected function sortKey(string $dimension, array $row, array $titles): int
    {
        $value = $row[$dimension] ?? null;

        if ($value === null) {
            return PHP_INT_MAX;
        }

        return (int) array_search($value, array_keys($titles[$dimension] ?? []), true);
    }

    /**
     * Media minuti/pz di un nodo.
     *
     * @param  array<string, mixed>  $row
     */
    protected function average(array $row): float
    {
        $minutes = (float) ($row['total_minutes'] ?? 0);
        $quantity = (float) ($row['quantity'] ?? 0);

        return $quantity > 0 ? round($minutes / $quantity, 2) : 0.0;
    }

    /**
     * Dimensioni del raggruppamento: l'operatore è sempre il primo livello.
     *
     * @return array<int, string>
     */
    protected function dimensions(): array
    {
        return [OperatorStatDimensions::OPERATOR, ...$this->chosenDimensions()];
    }

    /**
     * Livelli scelti dall'utente, senza l'operatore.
     *
     * In modalità standard seguono la select "Raggruppamento"; in modalità
     * avanzata seguono i livelli composti nel repeater.
     *
     * @return array<int, string>
     */
    protected function chosenDimensions(): array
    {
        if ($this->data['advanced'] ?? false) {
            $chosen = OperatorStatDimensions::advancedDimensions($this->data['groupBy'] ?? null);

            // Nessun livello scelto: mostrare solo l'operatore sarebbe inutile.
            return $chosen === [] ? OperatorStatDimensions::defaultGroupBy() : $chosen;
        }

        return OperatorStatDimensions::groupTypeDimensions($this->data['groupType'] ?? null);
    }

    /**
     * @return array<int, int>
     */
    protected function operatorIds(): array
    {
        return OperatorStatState::normalizeOperators($this->data['operators'] ?? null);
    }

    /**
     * @return array<string, string>
     */
    protected function detailRow(object $row): array
    {
        return [
            'day' => $row->start_at ? Carbon::parse($row->start_at)->format('d/m/Y') : '—',
            'start' => $row->start_at ? Carbon::parse($row->start_at)->format('H:i') : '—',
            'end' => $row->end_at ? Carbon::parse($row->end_at)->format('H:i') : '—',
            'minutes' => number_format((float) $row->total_minutes, 2, ',', '.'),
            'operator' => OperatorStatDimensions::titles('operator_id')[$row->operator_id] ?? '—',
            'process_type' => $row->process_type ?? '—',
            'product' => trim(($row->product_code ?? '—').' '.($row->product_description ? '— '.$row->product_description : '')),
            'order' => $row->order_number ? 'n.'.$row->order_number : '—',
            'customer' => $row->customer_name ?? '—',
            'quantity' => (float) $row->quantity > 0 ? (string) round((float) $row->quantity, 2) : '',
        ];
    }

    /**
     * Riga 1 dell'export: filtro applicato alla statistica.
     *
     * @param  array<int, string>  $dimensions
     */
    protected function filterDescription(array $dimensions): string
    {
        $period = (string) ($this->data['period'] ?? '');
        $operators = OperatorStatDimensions::titles('operator_id');

        $parts = [
            'Registro tempi '.($period !== ''
                ? 'dal '.str_replace(' - ', ' al ', $period)
                : 'in tutte le date'),
            'Operatori: '.$this->listText(array_values(array_intersect_key(
                $operators,
                array_flip($this->operatorIds()),
            ))),
            'Raggruppamento: '.implode(' -> ', array_map([OperatorStatDimensions::class, 'label'], $dimensions)),
        ];

        return implode('  |  ', $parts);
    }

    /**
     * @param  array<int, string>  $labels
     */
    protected function listText(array $labels): string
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

    protected function hm(float $minutes): string
    {
        $seconds = (int) round($minutes * 60);

        return sprintf('%02d:%02d:%02d', intdiv($seconds, 3600), intdiv($seconds % 3600, 60), $seconds % 60);
    }
}
