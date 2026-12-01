<?php

namespace App\Exports;

use App\Statistics\OperatorStatDimensions;
use Maatwebsite\Excel\Concerns\FromArray;
use Maatwebsite\Excel\Concerns\ShouldAutoSize;
use Maatwebsite\Excel\Concerns\WithHeadings;
use Maatwebsite\Excel\Concerns\WithMapping;
use Maatwebsite\Excel\Concerns\WithStyles;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;

/**
 * Export Excel delle Statistiche Lavorazioni.
 *
 * Le colonne di raggruppamento sono dinamiche (select o repeater), quindi
 * headings e celle si costruiscono dalle dimensioni effettive.
 */
class StatsExport extends StatisticExport implements FromArray, ShouldAutoSize, WithHeadings, WithMapping, WithStyles
{
    /**
     * @param  array<int, array<string, mixed>>  $records
     * @param  array<int, string>  $dimensions  livelli di raggruppamento nell'ordine scelto
     * @param  string  $filterDescription  riga 1 del foglio: filtro applicato
     */
    public function __construct(
        public array $records,
        public array $dimensions = [],
        public string $filterDescription = '',
    ) {}

    public function filterDescription(): string
    {
        return $this->filterDescription !== ''
            ? $this->filterDescription
            : 'Statistiche lavorazioni';
    }

    public function array(): array
    {
        return $this->records;
    }

    public function headings(): array
    {
        $dimensions = $this->dimensions ?: ['label'];

        return [
            ...array_map([OperatorStatDimensions::class, 'label'], $dimensions),
            'Qta',
            'Totale Minuti',
            'Media Minuti / Pz',
            'Media / Pz [h:m:s]',
        ];
    }

    public function map($row): array
    {
        $dimensions = $this->dimensions ?: ['label'];
        $titles = [];

        foreach ($dimensions as $dimension) {
            $titles[$dimension] ??= OperatorStatDimensions::titles($dimension);
        }

        $cells = [];

        // La foglia arriva come lvl 99: in export è l'ultimo livello scelto.
        $level = (int) ($row['lvl'] ?? 0) === 99 ? count($dimensions) : (int) ($row['lvl'] ?? 0);

        foreach ($dimensions as $index => $dimension) {
            // Come in tabella: il valore compare solo sulla riga del proprio
            // livello, così la gerarchia resta leggibile anche qui.
            $cells[] = $level === $index + 1
                ? (string) ($titles[$dimension][$row[$dimension] ?? null] ?? '')
                : '';
        }

        return [
            ...$cells,
            $row['quantity'] > 0 ? $row['quantity'] : '',
            $row['total_minutes'] > 0 ? $row['total_minutes'] : '',
            $row['avg_minutes'] > 0 ? $row['avg_minutes'] : '',
            $row['avg_minutes'] > 0 ? $this->hm((float) $row['avg_minutes']) : '',
        ];
    }

    public function styles(Worksheet $sheet)
    {
        // La riga 1 è la descrizione del filtro: l'header in grassetto è la 2.
        return $this->headingStyles();
    }

    protected function hm(float $minutes): string
    {
        $seconds = (int) round($minutes * 60);

        return sprintf('%02d:%02d:%02d', intdiv($seconds, 3600), intdiv($seconds % 3600, 60), $seconds % 60);
    }
}
