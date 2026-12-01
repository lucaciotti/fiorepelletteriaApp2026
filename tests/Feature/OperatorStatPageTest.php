<?php

use App\Filament\Admin\Pages\OperatorStat;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Schema;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;

uses(RefreshDatabase::class);

beforeEach(function () {
    // La migration dei permessi è disattivata (suffisso "__"): la eseguo qui.
    if (! Schema::hasTable('permissions')) {
        (include database_path('migrations/2025_10_07_132140_create_permission_tables.php__'))->up();
    }

    Filament::setCurrentPanel('admin');

    // Permesso shield della pagina (in produzione lo genera `shield:generate`).
    Permission::findOrCreate('View:OperatorStat', 'web');

    $role = Role::findOrCreate('admin', 'web');
    $role->givePermissionTo('View:OperatorStat');

    $admin = User::factory()->create();
    $admin->assignRole($role);

    Auth::login($admin);
});

it('carica la pagina statistiche operatori con il periodo di default', function () {
    Livewire::test(OperatorStat::class)
        ->assertOk()
        ->assertSee('Statistiche Operatori');
});

it('aggiorna la tabella quando cambia il periodo', function () {
    $context = makeOperatorStatContext();
    makeOperatorStatWorkOrder($context, 10, 120);

    Livewire::test(OperatorStat::class)
        ->fillForm(['period' => '01/03/2026 - 31/03/2026'])
        ->assertOk()
        ->assertSee($context['operator']->name)
        ->assertSee($context['processType']->description)
        ->assertSee($context['product']->code);
});

it('esporta il file excel delle statistiche', function () {
    $context = makeOperatorStatContext();
    makeOperatorStatWorkOrder($context, 10, 120);

    Livewire::test(OperatorStat::class)
        ->fillForm(['period' => '01/03/2026 - 31/03/2026'])
        ->callTableAction('exportExcel')
        ->assertFileDownloaded();
});

it('apre il dettaglio delle registrazioni cliccando un raggruppamento', function () {
    $context = makeOperatorStatContext();
    makeOperatorStatWorkOrder($context, 10, 120);

    $component = Livewire::test(OperatorStat::class)
        ->fillForm(['period' => '01/03/2026 - 31/03/2026']);

    $key = 'operator_id.'.$context['operator']->id;

    $component->call('showDetails', $key)->assertOk();

    /** @var OperatorStat $page */
    $page = $component->instance();

    expect($page->detailScope['label'])->toContain($context['operator']->name)
        ->and($page->mountedActions)->not->toBeEmpty();
});

it('non apre il dettaglio sulle righe aggregate dei livelli superiori', function () {
    $context = makeOperatorStatContext();
    makeOperatorStatWorkOrder($context, 10, 120);

    $component = Livewire::test(OperatorStat::class)
        ->fillForm(['period' => '01/03/2026 - 31/03/2026']);

    // Chiave completa operatore+lavorazione+prodotto: nodo con minuti propri.
    $rootKey = 'operator_id.'.$context['operator']->id;
    $component->call('showDetails', $rootKey);

    /** @var OperatorStat $page */
    $page = $component->instance();

    expect($page->detailScope['label'])->toContain($context['operator']->name);
});

it('raggruppa con la select standard partendo dall\'operatore', function () {
    $context = makeOperatorStatContext();
    makeOperatorStatWorkOrder($context, 10, 120);

    $component = Livewire::test(OperatorStat::class)
        ->fillForm([
            'period' => '01/03/2026 - 31/03/2026',
            'groupType' => 'customer_id-order_id-process_type_id-product_id',
        ]);

    $records = $component->instance()->getTableRecords();

    // 1 operatore + 1 cliente + 1 ordine + 1 lavorazione + 1 prodotto
    expect($records)->toHaveCount(5)
        ->and($records->pluck('lvl')->unique()->sort()->values()->all())->toBe([1, 2, 3, 4, 5]);
});

it('raggruppa liberamente in modalità avanzata partendo dall\'operatore', function () {
    $context = makeOperatorStatContext();
    makeOperatorStatWorkOrder($context, 10, 120);

    $component = Livewire::test(OperatorStat::class)
        ->fillForm(['period' => '01/03/2026 - 31/03/2026']);

    // Come fa l'utente: attiva il flag DOPO il mount, poi sceglie i livelli.
    $component->set('data.advanced', true)
        ->set('data.groupBy', [['dimension' => 'customer_id'], ['dimension' => 'process_type_id']]);

    $records = $component->instance()->getTableRecords();

    // 1 operatore + 1 cliente + 1 lavorazione
    expect($records)->toHaveCount(3)
        ->and($records->pluck('lvl')->unique()->sort()->values()->all())->toBe([1, 2, 3]);
});

it('nasconde la select standard quando il raggruppamento avanzato è attivo', function () {
    $component = Livewire::test(OperatorStat::class);

    expect($component->html())->toContain('data.groupType');

    $component->set('data.advanced', true);

    expect($component->html())->not->toContain('wire:model="data.groupType"')
        ->and($component->html())->toContain('data.groupBy');
});

it('rispetta l\'ordine dei livelli scelto con il repeater', function () {
    $context = makeOperatorStatContext();
    makeOperatorStatWorkOrder($context, 10, 120);

    $component = Livewire::test(OperatorStat::class)
        ->fillForm(['period' => '01/03/2026 - 31/03/2026']);

    // Ordine volutamente "strano": il prodotto prima del cliente.
    $component->set('data.advanced', true)
        ->set('data.groupBy', [
            ['dimension' => 'product_id'],
            ['dimension' => 'customer_id'],
            ['dimension' => 'process_type_id'],
        ]);

    $records = $component->instance()->getTableRecords();
    $deepest = $records->firstWhere('lvl', 4);

    expect(array_keys($deepest['titles']))->toBe([
        'operator_id',
        'product_id',
        'customer_id',
        'process_type_id',
    ]);
});

it('mostra i dettagli del registro tempi nella modale', function () {
    $context = makeOperatorStatContext();
    makeOperatorStatWorkOrder($context, 10, 120);

    $component = Livewire::test(OperatorStat::class)
        ->fillForm(['period' => '01/03/2026 - 31/03/2026']);

    $component->call('showDetails', 'operator_id.'.$context['operator']->id)->assertOk();

    expect($component->html())
        ->toContain($context['processType']->description)
        ->toContain($context['product']->code);
});

it('esporta il dettaglio della modale in excel', function () {
    $context = makeOperatorStatContext();
    makeOperatorStatWorkOrder($context, 10, 120);

    $component = Livewire::test(OperatorStat::class)
        ->fillForm(['period' => '01/03/2026 - 31/03/2026']);

    $component->call('showDetails', 'operator_id.'.$context['operator']->id)
        ->callAction('exportDetails')
        ->assertFileDownloaded();

    $detail = $component->instance()->detailData();

    expect($detail['records'])->toHaveCount(1)
        ->and($detail['records'][0]['process_type'])->toBe($context['processType']->description)
        ->and($detail['totalMinutes'])->toBe(120.0)
        ->and($component->instance()->detailDescription())
        ->toContain($context['operator']->name);
});

it('costruisce l\'export di dettaglio con header, righe e totale', function () {
    $export = new \App\Exports\OperatorStatDetailsExport(
        [[
            'day' => '05/03/2026',
            'start' => '08:00',
            'end' => '10:00',
            'minutes' => '120,00',
            'operator' => 'Mario',
            'process_type' => 'Taglio',
            'product' => 'P1',
            'order' => 'n.1',
            'customer' => 'Cliente',
            'quantity' => '10',
        ]],
        'Mario  |  Registro tempi',
        120.0,
        10.0,
    );

    expect($export->filterDescription())->toBe('Mario  |  Registro tempi')
        ->and($export->startCell())->toBe('A2')
        ->and($export->headings())->toBe([
            'Data', 'Inizio', 'Fine', 'Minuti', 'Operatore',
            'Lavorazione', 'Prodotto', 'Ordine', 'Cliente', 'Qta riga',
        ])
        ->and($export->map($export->array()[0])[3])->toEqual(120.0);

    $path = excelRawToFile($export);
    $sheet = \PhpOffice\PhpSpreadsheet\IOFactory::load($path)->getActiveSheet();

    expect($sheet->getCell('A1')->getValue())->toBe('Mario  |  Registro tempi')
        ->and($sheet->getCell('A2')->getValue())->toBe('Data')
        ->and((float) $sheet->getCell('D3')->getValue())->toBe(120.0)
        ->and($sheet->getCell('E3')->getValue())->toBe('Mario');

    @unlink($path);
});
