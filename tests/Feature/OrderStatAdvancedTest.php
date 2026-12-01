<?php

use App\Exports\OperatorStatExport;
use App\Exports\StatsExport;
use App\Livewire\OrderStat\FormChoice;
use App\Livewire\OrderStat\StatTable;
use App\Models\Order;
use App\Statistics\OrderStatState;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;

uses(RefreshDatabase::class);

/**
 * Scrive su file temporaneo l'export e ne ritorna il percorso, per poterlo
 * rileggere con PhpSpreadsheet (verifica di righe e celle).
 */
function excelRawToFile(object $export): string
{
    $raw = Maatwebsite\Excel\Facades\Excel::raw($export, Maatwebsite\Excel\Excel::XLSX);
    $path = tempnam(sys_get_temp_dir(), 'stat').'.xlsx';
    file_put_contents($path, $raw);

    return $path;
}

it('usa i livelli del repeater in modalità avanzata, nell\'ordine scelto', function () {
    OrderStatState::setAdvanced(true);
    OrderStatState::setAdvancedGroupBy([
        ['dimension' => 'process_type_id'],
        ['dimension' => 'customer_id'],
    ]);

    expect(OrderStatState::dimensions())->toBe(['process_type_id', 'customer_id']);

    // Senza livelli validi si ricade sulla select standard.
    OrderStatState::setAdvancedGroupBy([]);

    expect(OrderStatState::dimensions())->toBe(explode('-', OrderStatState::groupType()));

    OrderStatState::setAdvanced(false);
});

it('accetta l\'operatore fra i livelli del raggruppamento avanzato', function () {
    OrderStatState::setAdvanced(true);
    OrderStatState::setAdvancedGroupBy([
        ['dimension' => 'operator_id'],
        ['dimension' => 'process_type_id'],
    ]);

    expect(OrderStatState::dimensions())->toBe(['operator_id', 'process_type_id']);

    OrderStatState::setAdvanced(false);
    OrderStatState::setAdvancedGroupBy([]);
});

it('salva la modalità avanzata del form quando l\'utente la attiva', function () {
    OrderStatState::setAdvanced(false);
    OrderStatState::setAdvancedGroupBy([]);

    Livewire::test(FormChoice::class)
        ->set('advanced', true)
        ->set('groupBy', [
            ['dimension' => 'customer_id'],
            ['dimension' => 'process_type_id'],
        ]);

    expect(OrderStatState::advanced())->toBeTrue()
        ->and(OrderStatState::dimensions())->toBe(['customer_id', 'process_type_id']);
});

it('mostra il valore di ogni livello solo nella propria colonna', function () {
    $base = makeOrderStatBase();
    $order = Order::create(['number' => 'A1', 'customer_id' => $base[0]->id]);
    makeOrderStatWorkOrder($base, $order, '2026-03-05 08:00:00', '2026-03-05 10:00:00', 120);

    OrderStatState::setAdvanced(false);
    OrderStatState::setGroupType('customer_id-order_id-product_id-process_type_id');
    OrderStatState::setPeriod('01/03/2026 - 31/03/2026');

    $records = Livewire::test(StatTable::class)->instance()->getTableRecords();
    $export = new StatsExport($records->all(), OrderStatState::dimensions(), 'test');

    $rows = array_values($records->map(fn (array $row): array => $export->map($row))->all());

    // La riga del cliente (lvl 1) ha solo la prima colonna valorizzata.
    expect($rows[0][0])->toBe($base[0]->name)
        ->and($rows[0][1])->toBe('')
        ->and($rows[0][2])->toBe('');

    // La riga foglia (lvl 5) ha solo l'ultima colonna valorizzata.
    $leaf = $rows[count($rows) - 1];

    expect($leaf[0])->toBe('')
        ->and($leaf[3])->toBe($base[3]->description)
        ->and($leaf[4])->toBe(10.0);
});

it('esporta con il nome OrderStat e con la riga del filtro sopra l\'header', function () {
    $base = makeOrderStatBase();
    $order = Order::create(['number' => 'A2', 'customer_id' => $base[0]->id]);
    makeOrderStatWorkOrder($base, $order, '2026-03-05 08:00:00', '2026-03-05 10:00:00', 120);

    OrderStatState::setPeriod('01/03/2026 - 31/03/2026');

    $component = Livewire::test(StatTable::class)->callTableAction('exportExcel');

    $download = $component->effects['download'] ?? [];

    expect($download['name'] ?? '')->toStartWith('OrderStat_')
        ->and($download['name'] ?? '')->toEndWith('.xlsx');
});

it('scrive la riga del filtro sopra l\'header e i dati dalla riga 3', function () {
    $base = makeOrderStatBase();
    $order = Order::create(['number' => 'A3', 'customer_id' => $base[0]->id]);
    makeOrderStatWorkOrder($base, $order, '2026-03-05 08:00:00', '2026-03-05 10:00:00', 120);

    OrderStatState::setAdvanced(false);
    OrderStatState::setGroupType('product_id-process_type_id');
    OrderStatState::setPeriod('01/03/2026 - 31/03/2026');
    OrderStatState::setFilter('customers', []);
    OrderStatState::setFilter('products', []);
    OrderStatState::setFilter('operators', []);

    $livewire = Livewire::test(StatTable::class);
    $description = $livewire->instance()->exportFilterDescription();

    expect($description)->toContain('Lavorazioni concluse dal 01/03/2026 al 31/03/2026')
        ->and($description)->toContain('Clienti: tutti')
        ->and($description)->toContain('Raggruppamento: Prodotto -> Lavorazione');

    $records = $livewire->instance()->getTableRecords();
    $path = excelRawToFile(new StatsExport($records->all(), OrderStatState::dimensions(), $description));
    $sheet = \PhpOffice\PhpSpreadsheet\IOFactory::load($path)->getActiveSheet();

    // Riga 1: filtro applicato. Riga 2: header. Riga 3: primo dato.
    expect($sheet->getCell('A1')->getValue())->toBe($description)
        ->and($sheet->getCell('A2')->getValue())->toBe('Prodotto')
        ->and($sheet->getCell('B2')->getValue())->toBe('Lavorazione')
        ->and($sheet->getCell('A3')->getValue())->toBe($base[1]->code)
        ->and((string) $sheet->getCell('A4')->getValue())->toBe('')
        ->and($sheet->getCell('B4')->getValue())->toBe($base[3]->description);

    @unlink($path);
});

it('esporta le statistiche operatori con il nome OperatorStat', function () {
    $export = new OperatorStatExport([], ['operator_id'], ['operator_id' => 'Operatore'], 'riga filtro');

    expect($export->filterDescription())->toBe('riga filtro')
        ->and($export->startCell())->toBe('A2')
        ->and($export->headings()[0])->toBe('Operatore');

    $path = excelRawToFile($export);
    $sheet = \PhpOffice\PhpSpreadsheet\IOFactory::load($path)->getActiveSheet();

    expect($sheet->getCell('A1')->getValue())->toBe('riga filtro')
        ->and($sheet->getCell('A2')->getValue())->toBe('Operatore');

    @unlink($path);
});
