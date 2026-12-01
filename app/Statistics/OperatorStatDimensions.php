<?php

namespace App\Statistics;

use App\Models\Customer;
use App\Models\Operator;
use App\Models\Order;
use App\Models\ProcessType;
use App\Models\Product;

/**
 * Dimensioni con cui raggruppare le statistiche operatori.
 *
 * Il raggruppamento parte sempre dall'operatore: l'utente sceglie solo i
 * livelli successivi (lavorazione, prodotto, ordine, cliente) e in che
 * ordine metterli.
 */
class OperatorStatDimensions
{
    public const OPERATOR = 'operator_id';

    /**
     * @return array<string, array{label: string, title: string, model: class-string, orderBy: string, titleColumn: string}>
     */
    public static function all(): array
    {
        return [
            'process_type_id' => [
                'label' => 'Lavorazione',
                'title' => 'process_type',
                'model' => ProcessType::class,
                'orderBy' => 'description',
                'titleColumn' => 'description',
            ],
            'product_id' => [
                'label' => 'Prodotto',
                'title' => 'product_code',
                'model' => Product::class,
                'orderBy' => 'code',
                'titleColumn' => 'code',
            ],
            'order_id' => [
                'label' => 'n. Ordine',
                'title' => 'order_number',
                'model' => Order::class,
                'orderBy' => 'number',
                'titleColumn' => 'number',
            ],
            'customer_id' => [
                'label' => 'Cliente',
                'title' => 'customer_name',
                'model' => Customer::class,
                'orderBy' => 'name',
                'titleColumn' => 'name',
            ],
        ];
    }

    /**
     * Etichetta di una dimensione, operatore compreso.
     */
    public static function label(string $dimension): string
    {
        if ($dimension === self::OPERATOR) {
            return 'Operatore';
        }

        return self::all()[$dimension]['label'] ?? $dimension;
    }

    /**
     * Colonna della query che porta il testo da mostrare per la dimensione.
     */
    public static function titleColumn(string $dimension): string
    {
        if ($dimension === self::OPERATOR) {
            return 'operator_name';
        }

        return self::all()[$dimension]['title'] ?? $dimension;
    }

    /**
     * Chiavi accettate da un livello di raggruppamento.
     *
     * @return array<int, string>
     */
    public static function keys(): array
    {
        return array_keys(self::all());
    }

    /**
     * @return array<int, string>
     */
    public static function defaultGroupBy(): array
    {
        return ['process_type_id', 'product_id'];
    }

    /**
     * Ordine canonico dei livelli in modalità avanzata: dal più ampio al più
     * stretto, così ogni combinazione resta leggibile come un albero
     * (cliente → ordine → lavorazione → prodotto).
     *
     * @var array<int, string>
     */
    public const ADVANCED_ORDER = ['customer_id', 'order_id', 'process_type_id', 'product_id'];

    /**
     * Etichette per la scelta libera dei livelli (senza il nome della tabella,
     * che qui non serve all'utente).
     *
     * @return array<string, string>
     */
    public static function advancedOptions(): array
    {
        $options = [];

        foreach (self::ADVANCED_ORDER as $dimension) {
            $options[$dimension] = self::label($dimension);
        }

        return $options;
    }

    /**
     * Livelli selezionati, filtrati e riportati nell'ordine canonico.
     *
     * @param  array<int|string, mixed>|null  $selected
     * @return array<int, string>
     */
    public static function advancedDimensions(?array $selected): array
    {
        $selected = array_values(array_filter((array) $selected, 'is_string'));

        return array_values(array_filter(
            self::ADVANCED_ORDER,
            fn (string $dimension): bool => in_array($dimension, $selected, true),
        ));
    }

    /**
     * Raggruppamenti predefiniti proposti nella select semplice.
     *
     * @return array<string, string>
     */
    public static function groupTypes(): array
    {
        return [
            'process_type_id' => 'Operatore → Lavorazione',
            'process_type_id-product_id' => 'Operatore → Lavorazione → Prodotto',
            'customer_id' => 'Operatore → Cliente',
            'customer_id-order_id-process_type_id-product_id' => 'Operatore → Cliente → Ordine → Lavorazione → Prodotto',
        ];
    }

    /**
     * Opzioni della select "Raggruppamento".
     *
     * @return array<string, string>
     */
    public static function groupTypeOptions(): array
    {
        return self::groupTypes();
    }

    public static function defaultGroupType(): string
    {
        return 'process_type_id-product_id';
    }

    /**
     * Livelli (senza l'operatore) di un raggruppamento predefinito.
     *
     * @return array<int, string>
     */
    public static function groupTypeDimensions(?string $groupType): array
    {
        $groupType = (string) $groupType;

        if (! array_key_exists($groupType, self::groupTypes())) {
            $groupType = self::defaultGroupType();
        }

        return array_values(array_filter(
            explode('-', $groupType),
            fn (string $dimension): bool => in_array($dimension, self::keys(), true),
        ));
    }

    /**
     * @return array<string, string>
     */
    public static function options(): array
    {
        $options = [];

        foreach (self::all() as $key => $dimension) {
            $options[$key] = $dimension['label'].' ('.strtolower((new ($dimension['model']))->getTable()).')';
        }

        return $options;
    }

    /**
     * Mappa id => testo per una dimensione, nell'ordine naturale dei valori.
     *
     * @return array<int, string>
     */
    public static function titles(string $dimension): array
    {
        if ($dimension === self::OPERATOR) {
            return Operator::query()->orderBy('name')->pluck('name', 'id')->all();
        }

        $dimension = self::all()[$dimension] ?? null;

        if ($dimension === null) {
            return [];
        }

        return $dimension['model']::query()
            ->orderBy($dimension['orderBy'])
            ->pluck($dimension['titleColumn'], 'id')
            ->all();
    }
}
