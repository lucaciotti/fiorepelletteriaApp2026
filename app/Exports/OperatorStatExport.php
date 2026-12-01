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
 *
 * Le colonne di raggruppamento sono dinamiche (l'utente sceglie i livelli),
 * quindi headings e celle vengono costruiti a partire da `$dimensions`.
 */
class OperatorStatExport extends StatisticExport implements FromArray, ShouldAutoSize, WithHeadings, WithMapping, WithStyles
{
    /**
     * @param  array<int, array<string, mixed>>  $records
     * @param  array<int, string>  $dimensions  livelli di raggruppamento, operatore compreso
     */
    /**
     * @param  string  $filterDescription  riga 1 del foglio: filtro applicato
     */
    public function __construct(
        public array $records,
        public array $dimensions = [],
        public array $labels = [],
        public string $filterDescription = '',
    ) {}

    public function filterDescription(): string
    {
        return $this->filterDescription !== ''
            ? $this->filterDescription
            : 'Statistiche operatori';
    }

    public function array(): array
    {
        return $this->records;
    }

    public function headings(): array
    {
        $groupHeadings = array_map(
            fn (string $dimension): string => $this->labels[$dimension] ?? $dimension,
            $this->dimensions ?: ['label'],
        );

        return [
            ...$groupHeadings,
            'Registrazioni',
            'Lavorazioni',
            'Qta',
            'Totale Minuti',
            'Media Minuti / Pz',
            'Media / Pz [h:m:s]',
        ];
    }

    public function map($row): array
    {
        // Ogni livello espone il proprio testo in `titles`; le righe senza
        // dimensioni (formato vecchio) ripiegano su `label`.
        $groupCells = [];

        foreach ($this->dimensions ?: ['label'] as $dimension) {
            $groupCells[] = $row['titles'][$dimension] ?? $row['label'] ?? '';
        }

        return [
            ...$groupCells,
            $row['record_times'] > 0 ? $row['record_times'] : '',
            $row['work_orders'] > 0 ? $row['work_orders'] : '',
            $row['quantity'] > 0 ? $row['quantity'] : '',
            $row['total_minutes'] > 0 ? $row['total_minutes'] : '',
            $row['avg_minutes'] > 0 ? $row['avg_minutes'] : '',
            $row['avg_hm'] ?: '',
        ];
    }

    public function styles(Worksheet $sheet)
    {
        // La riga 1 è la descrizione del filtro (gestita da StatisticExport),
        // quindi l'header in grassetto è la riga 2.
        return $this->headingStyles();
    }
}
