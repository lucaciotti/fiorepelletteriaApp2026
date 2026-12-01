<?php

namespace App\Statistics;

use Carbon\Carbon;
use Illuminate\Support\Facades\Session;

/**
 * Incapsula lo stato della pagina "Statistiche Lavorazioni".
 *
 * Nota: usa la Session, quindi è condiviso tra le schede dello stesso browser
 * (rischio multi-tab). Centralizzare qui evita accessi diretti sparsi.
 */
class OrderStatState
{
    public const DEFAULT_GROUP_TYPE = 'customer_id-order_id-product_id-process_type_id';

    private const LEGACY_GROUP_TYPE = 'customer_id-number-product_id-process_type_id';

    private const GROUP_TYPE = 'orderstat.form.groupType';

    private const ADVANCED = 'orderstat.form.advanced';

    private const ADVANCED_GROUP_BY = 'orderstat.form.groupBy';

    private const FILTERS = [
        'products' => 'orderstat.form.filter.products',
        'customers' => 'orderstat.form.filter.customers',
        'operators' => 'orderstat.form.filter.operators',
    ];

    private const PERIOD = 'orderstat.form.filter.period';

    public static function groupType(): string
    {
        $groupType = Session::get(self::GROUP_TYPE);

        if (! $groupType || $groupType === self::LEGACY_GROUP_TYPE) {
            $groupType = self::DEFAULT_GROUP_TYPE;
            Session::put(self::GROUP_TYPE, $groupType);
        }

        return $groupType;
    }

    public static function setGroupType(string $groupType): void
    {
        Session::put(self::GROUP_TYPE, $groupType);
    }

    public static function advanced(): bool
    {
        return (bool) Session::get(self::ADVANCED, false);
    }

    public static function setAdvanced(bool $advanced): void
    {
        Session::put(self::ADVANCED, $advanced);
    }

    /**
     * Livelli scelti col repeater (operatore compreso, in ordine libero).
     *
     * @return array<int, string>
     */
    public static function advancedGroupBy(): array
    {
        return OperatorStatDimensions::advancedDimensions(Session::get(self::ADVANCED_GROUP_BY), true);
    }

    /**
     * @param  array<int, mixed>  $levels
     */
    public static function setAdvancedGroupBy(array $levels): void
    {
        Session::put(self::ADVANCED_GROUP_BY, $levels);
    }

    /**
     * Dimensioni di raggruppamento effettive: i livelli del repeater in
     * modalità avanzata, altrimenti quelli della select.
     *
     * @return array<int, string>
     */
    public static function dimensions(): array
    {
        if (self::advanced()) {
            $dimensions = self::advancedGroupBy();

            if ($dimensions !== []) {
                return $dimensions;
            }
        }

        return array_values(array_filter(
            explode('-', self::groupType()),
            fn (string $dimension): bool => $dimension !== '',
        ));
    }

    /**
     * @return array{products: array<int, mixed>, customers: array<int, mixed>, operators: array<int, mixed>}
     */
    public static function filters(): array
    {
        return [
            'products' => Session::get(self::FILTERS['products']) ?? [],
            'customers' => Session::get(self::FILTERS['customers']) ?? [],
            'operators' => Session::get(self::FILTERS['operators']) ?? [],
        ];
    }

    /**
     * @param  array<int, mixed>  $values
     */
    public static function setFilter(string $name, array $values): void
    {
        if (isset(self::FILTERS[$name])) {
            Session::put(self::FILTERS[$name], $values);
        }
    }

    /**
     * Periodo selezionato in formato date-range picker (`d/m/Y - d/m/Y`).
     */
    public static function periodString(): ?string
    {
        $period = Session::get(self::PERIOD);

        return is_string($period) && str_contains($period, ' - ') ? $period : null;
    }

    public static function setPeriod(?string $period): void
    {
        if ($period === null || trim($period) === '') {
            Session::forget(self::PERIOD);

            return;
        }

        Session::put(self::PERIOD, $period);
    }

    /**
     * Estremi del periodo: null, null quando non è stato scelto alcun periodo.
     *
     * @return array{0: ?Carbon, 1: ?Carbon}
     */
    public static function period(): array
    {
        $period = self::periodString();

        if ($period === null) {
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
}
