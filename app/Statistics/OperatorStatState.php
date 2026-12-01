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
     * Livelli di raggruppamento scelti dall'utente, in ordine.
     *
     * Il repeater è "simple", quindi il suo stato è un elenco di stringhe; per
     * robustezza accetto anche la forma a mappa con chiave `dimension`.
     *
     * @param  array<int|string, mixed>|null  $groupBy
     * @return array<int, string>
     */
    public static function normalizeGroupBy(?array $groupBy): array
    {
        $dimensions = [];

        foreach ((array) $groupBy as $level) {
            if (is_array($level)) {
                $level = $level['dimension'] ?? null;
            }

            if (! is_string($level) || ! in_array($level, OperatorStatDimensions::keys(), true)) {
                continue;
            }

            $dimensions[$level] = $level;
        }

        // Senza livelli la tabella mostrerebbe solo l'operatore: default sicuro.
        return $dimensions === [] ? OperatorStatDimensions::defaultGroupBy() : array_values($dimensions);
    }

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
