<?php

namespace App\Exports;

use Maatwebsite\Excel\Concerns\FromArray;
use Maatwebsite\Excel\Concerns\ShouldAutoSize;
use Maatwebsite\Excel\Concerns\WithHeadings;
use Maatwebsite\Excel\Concerns\WithMapping;
use Maatwebsite\Excel\Concerns\WithStyles;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;

/**
 * Export Excel delle statistiche operatori, stesso impianto di StatsExport:
 * intestazioni, righe con le stringhe già formattate (h:m:s) e prima riga in grassetto.
 */
class OperatorStatExport implements FromArray, ShouldAutoSize, WithHeadings, WithMapping, WithStyles
{
    /**
     * @param  array<int, array<string, mixed>>  $records
     */
    public function __construct(public array $records) {}

    public function array(): array
    {
        return $this->records;
    }

    public function headings(): array
    {
        return [
            'Operatore / Lavorazione / Prodotto',
            'Lavorazioni',
            'Qta',
            'Totale Minuti',
            'Media Minuti / Pz',
            'Media / Pz [h:m:s]',
        ];
    }

    public function map($row): array
    {
        return [
            $row['label'],
            $row['work_orders'] > 0 ? $row['work_orders'] : '',
            $row['quantity'] > 0 ? $row['quantity'] : '',
            $row['total_minutes'] > 0 ? $row['total_minutes'] : '',
            $row['avg_minutes'] > 0 ? $row['avg_minutes'] : '',
            $row['avg_hm'] ?: '',
        ];
    }

    public function styles(Worksheet $sheet)
    {
        return [
            1 => ['font' => ['bold' => true]],
        ];
    }
}
