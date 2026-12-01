<?php

namespace App\Statistics;

use Illuminate\Support\Carbon;

/**
 * Normalizza i valori dei filtri della pagina Statistiche Operatori.
 *
 * Non c'è stato salvato in sessione: la pagina è un componente Livewire e i
 * filtri vivono nella sua proprietà pubblica `$data`. Qui stanno solo le
 * regole di normalizzazione/parsing condivise fra pagina e query.
 */
class OperatorStatState
{
    /**
     * @param  array<int, mixed>|null  $operatorIds
     * @return array<int, int>
     */
    public static function normalizeOperators(?array $operatorIds): array
    {
        return array_values(array_map('intval', array_filter((array) $operatorIds)));
    }

    /**
     * Estremi del periodo ("d/m/Y - d/m/Y") come [inizio, fine] inclusivi.
     *
     * @return array{0: Carbon|null, 1: Carbon|null}
     */
    public static function periodBounds(?string $period): array
    {
        $period = (string) $period;

        if (! str_contains($period, ' - ')) {
            return [null, null];
        }

        [$from, $to] = explode(' - ', $period, 2);

        try {
            return [
                Carbon::createFromFormat('d/m/Y', trim($from))->startOfDay(),
                Carbon::createFromFormat('d/m/Y', trim($to))->endOfDay(),
            ];
        } catch (\Throwable) {
            return [null, null];
        }
    }

    public static function defaultPeriod(): string
    {
        return now()->startOfMonth()->format('d/m/Y').' - '.now()->format('d/m/Y');
    }
}
