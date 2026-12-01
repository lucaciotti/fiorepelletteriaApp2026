<?php

namespace App\Exports;

use Maatwebsite\Excel\Concerns\WithCustomStartCell;
use Maatwebsite\Excel\Concerns\WithEvents;
use Maatwebsite\Excel\Events\AfterSheet;
use PhpOffice\PhpSpreadsheet\Style\Alignment;

/**
 * Base comune degli export delle statistiche.
 *
 * Mette una riga di intestazione sopra l'header con il filtro applicato
 * (periodo, filtri, raggruppamento), così il file resta leggibile da solo.
 * Header e dati partono dalla riga 2: le rotte usano `WithCustomStartCell`
 * (`A2`) e questa classe scrive la riga 1 nell'evento `AfterSheet`.
 */
abstract class StatisticExport implements WithCustomStartCell, WithEvents
{
    /**
     * Testo della riga 1: descrizione del filtro applicato.
     */
    abstract public function filterDescription(): string;

    /**
     * Riga 1 del foglio: intestazione in grassetto, corsivo e a capo.
     *
     * @return array<string, callable>
     */
    public function registerEvents(): array
    {
        return [
            AfterSheet::class => function (AfterSheet $event): void {
                $sheet = $event->sheet->getDelegate();
                $sheet->setCellValue('A1', $this->filterDescription());
                $sheet->getStyle('A1')->applyFromArray([
                    'font' => [
                        'bold' => true,
                        'italic' => true,
                        'size' => 11,
                        'color' => ['rgb' => 'FF444444'],
                    ],
                    'alignment' => [
                        'wrapText' => false,
                        'vertical' => Alignment::VERTICAL_CENTER,
                    ],
                ]);

                $lastColumn = $sheet->getHighestDataColumn(2);

                if ($lastColumn !== 'A') {
                    $sheet->mergeCells('A1:'.$lastColumn.'1');
                }

                $sheet->getRowDimension(1)->setRowHeight(22);

                // L'auto-size calcolerebbe la larghezza di A sulla riga 1
                // (testo lungo, ma unito su più colonne): la riporto al
                // contenuto reale delle colonne dei dati.
                $width = 12;

                foreach ($sheet->getColumnIterator('A', 'A') as $column) {
                    foreach ($column->getCellIterator('2') as $cell) {
                        $width = max($width, strlen((string) $cell->getValue()) + 2);
                    }
                }

                $sheet->getColumnDimension('A')
                    ->setAutoSize(false)
                    ->setWidth(min($width, 60));
            },
        ];
    }

    public function startCell(): string
    {
        return 'A2';
    }

    /**
     * Formatta "d/m/Y - d/m/Y" come "dal 01/03/2026 al 31/03/2026".
     */
    protected function periodText(?string $period, string $empty = 'tutte le date'): string
    {
        $period = trim((string) $period);

        if (! str_contains($period, ' - ')) {
            return $empty;
        }

        [$from, $to] = explode(' - ', $period, 2);

        return 'dal '.trim($from).' al '.trim($to);
    }

    /**
     * Elenco leggibile di etichette: "A, B e C" (vuoto -> $empty).
     *
     * @param  array<int, string>  $labels
     */
    protected function listText(array $labels, string $empty = 'tutti'): string
    {
        $labels = array_values(array_filter($labels, fn ($label): bool => trim((string) $label) !== ''));

        if ($labels === []) {
            return $empty;
        }

        if (count($labels) === 1) {
            return $labels[0];
        }

        $last = array_pop($labels);

        return implode(', ', $labels).' e '.$last;
    }

    /**
     * Grassetto sull'header (che ora è la riga 2).
     *
     * @return array<int|string, array<string, mixed>>
     */
    protected function headingStyles(): array
    {
        return [
            2 => ['font' => ['bold' => true, 'size' => 11]],
        ];
    }
}
