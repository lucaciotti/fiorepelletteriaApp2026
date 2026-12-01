<?php

namespace App\Filament\Admin\Pages;

use BackedEnum;
use BezhanSalleh\FilamentShield\Traits\HasPageShield;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;
use UnitEnum;

class OrderStat extends Page
{
    use HasPageShield;

    protected string $view = 'filament.pages.order-stat';

    protected static string|UnitEnum|null $navigationGroup = 'Statistiche';

    protected static ?int $navigationSort = 2;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedClipboardDocumentList;

    public static ?string $title = 'Statistiche Lavorazioni';

    /**
     * Il sottotitolo è reso in <p class="fi-header-subheading">: lo stile
     * (più piccolo e corsivo) è applicato solo a questa pagina via classe CSS.
     */
    protected ?string $subheading = 'Tutte le lavorazioni concluse. (I tempi fanno riferimento all\'intera lavorazione)';

    public function getPageClasses(): array
    {
        return ['fi-order-stat-page'];
    }

    // public static function canAccess(): bool
    // {
    //     return Auth::user()->hasRole('admin') || Auth::user()->hasRole('super_admin');
    // }

}
