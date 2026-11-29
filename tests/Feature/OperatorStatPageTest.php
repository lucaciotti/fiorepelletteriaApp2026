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
