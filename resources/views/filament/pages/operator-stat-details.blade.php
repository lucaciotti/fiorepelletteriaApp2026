<div class="fi-operator-stat-details">
    @if ($records->isEmpty())
        <p class="text-sm text-gray-500 dark:text-gray-400">
            Nessuna registrazione tempo nel nodo selezionato.
        </p>
    @else
        <div class="overflow-x-auto">
            <table class="fi-ta-table w-full text-sm">
                <thead>
                    <tr class="border-b border-gray-200 dark:border-white/10">
                        <th class="px-2 py-1 text-left font-semibold">Data</th>
                        <th class="px-2 py-1 text-left font-semibold">Inizio</th>
                        <th class="px-2 py-1 text-left font-semibold">Fine</th>
                        <th class="px-2 py-1 text-right font-semibold">Minuti</th>
                        <th class="px-2 py-1 text-left font-semibold">Operatore</th>
                        <th class="px-2 py-1 text-left font-semibold">Lavorazione</th>
                        <th class="px-2 py-1 text-left font-semibold">Prodotto</th>
                        <th class="px-2 py-1 text-left font-semibold">Ordine</th>
                        <th class="px-2 py-1 text-left font-semibold">Cliente</th>
                        <th class="px-2 py-1 text-right font-semibold">Qta riga</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach ($records as $record)
                        <tr class="border-b border-gray-100 dark:border-white/5">
                            <td class="px-2 py-1 whitespace-nowrap">{{ $record['day'] }}</td>
                            <td class="px-2 py-1 whitespace-nowrap">{{ $record['start'] }}</td>
                            <td class="px-2 py-1 whitespace-nowrap">{{ $record['end'] }}</td>
                            <td class="px-2 py-1 text-right whitespace-nowrap">{{ $record['minutes'] }}</td>
                            <td class="px-2 py-1 whitespace-nowrap">{{ $record['operator'] }}</td>
                            <td class="px-2 py-1 whitespace-nowrap">{{ $record['process_type'] }}</td>
                            <td class="px-2 py-1 whitespace-nowrap">{{ $record['product'] }}</td>
                            <td class="px-2 py-1 whitespace-nowrap">{{ $record['order'] }}</td>
                            <td class="px-2 py-1 whitespace-nowrap">{{ $record['customer'] }}</td>
                            <td class="px-2 py-1 text-right whitespace-nowrap">{{ $record['quantity'] }}</td>
                        </tr>
                    @endforeach
                </tbody>
                <tfoot>
                    <tr class="font-semibold">
                        <td class="px-2 py-1" colspan="3">Totale ({{ $records->count() }} registrazioni)</td>
                        <td class="px-2 py-1 text-right whitespace-nowrap">{{ $totalMinutes }}</td>
                        <td class="px-2 py-1" colspan="4"></td>
                        <td class="px-2 py-1"></td>
                        <td class="px-2 py-1 text-right whitespace-nowrap">{{ $totalQuantity }}</td>
                    </tr>
                </tfoot>
            </table>
        </div>
    @endif
</div>
