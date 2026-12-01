<?php

namespace App\Exports;

use Maatwebsite\Excel\Concerns\FromArray;
use Maatwebsite\Excel\Concerns\ShouldAutoSize;
use Maatwebsite\Excel\Concerns\WithHeadings;
use Maatwebsite\Excel\Concerns\WithMapping;
use Maatwebsite\Excel\Concerns\WithStyles;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;

/**
 * Export Excel del dettaglio "Registro tempi" di un nodo della statistica
 * operatori: una riga per registrazione tempo, con i totali in fondo.
 */
class OperatorStatDetailsExport extends StatisticExport implements FromArray, ShouldAutoSize, WithHeadings, WithMapping, WithStyles
{
    private const HEADINGS = [
        'Data',
        'Inizio',
        'Fine',
        'Minuti',
        'Operatore',
        'Lavorazione',
        'Prodotto',
        'Ordine',
        'Cliente',
        'Qta riga',
    ];

    /**
     * @param  array<int, array<string, mixed>>  $records  righe già formattate
     * @param  string  $filterDescription  riga 1 del foglio: filtro applicato
     */
    public function __construct(
        public array $records = [],
        public string $filterDescription = '',
        public float $totalMinutes = 0.0,
        public float $totalQuantity = 0.0,
    ) {}

    public function filterDescription(): string
    {
        return $this->filterDescription !== ''
            ? $this->filterDescription
            : 'Dettaglio registrazioni tempo';
    }

    public function array(): array
    {
        return $this->records;
    }

    public function headings(): array
    {
        return self::HEADINGS;
    }

    public function map($row): array
    {
        return [
            $row['day'] ?? '',
            $row['start'] ?? '',
            $row['end'] ?? '',
            ($row['minutes'] ?? '') === '' ? '' : (float) str_replace(',', '.', (string) $row['minutes']),
            $row['operator'] ?? '',
            $row['process_type'] ?? '',
            $row['product'] ?? '',
            $row['order'] ?? '',
            $row['customer'] ?? '',
            ($row['quantity'] ?? '') === '' ? '' : (float) $row['quantity'],
        ];
    }

    public function styles(Worksheet $sheet)
    {
        // Header in grassetto sulla riga 2: la riga 1 è la descrizione del
        // filtro, gestita da StatisticExport.
        return $this->headingStyles();
    }
}
