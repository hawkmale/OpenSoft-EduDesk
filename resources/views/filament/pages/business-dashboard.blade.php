<x-filament-panels::page>
    <div class="flex flex-wrap items-end gap-4">
        <div>
            <label for="dateFrom" class="mb-1 block text-sm font-medium text-gray-700 dark:text-gray-300">{{ __('From') }}</label>
            <input id="dateFrom" type="date" wire:model.live="dateFrom" class="rounded-lg border-gray-300 text-sm shadow-sm dark:border-gray-600 dark:bg-gray-700 dark:text-white">
        </div>
        <div>
            <label for="dateTo" class="mb-1 block text-sm font-medium text-gray-700 dark:text-gray-300">{{ __('To') }}</label>
            <input id="dateTo" type="date" wire:model.live="dateTo" class="rounded-lg border-gray-300 text-sm shadow-sm dark:border-gray-600 dark:bg-gray-700 dark:text-white">
        </div>
        <x-filament::button wire:click="loadReport" icon="heroicon-o-arrow-path" color="gray">{{ __('Refresh') }}</x-filament::button>
        <x-filament::button wire:click="exportCsv" icon="heroicon-o-arrow-down-tray">{{ __('Export CSV') }}</x-filament::button>
    </div>

    @if(!empty($reportData))
        <div class="grid grid-cols-1 gap-4 sm:grid-cols-2 xl:grid-cols-3">
            <x-filament::section>
                <div class="text-sm text-gray-500 dark:text-gray-400">{{ __('Invoices issued in period') }}</div>
                <div class="mt-2 text-2xl font-semibold">{{ number_format($reportData['issued_minor'] / 100, 2) }} {{ config('academico.currency_code', 'USD') }}</div>
                <div class="mt-1 text-xs text-gray-500">{{ __('Invoice value, not cash received') }}</div>
            </x-filament::section>
            <x-filament::section>
                <div class="text-sm text-gray-500 dark:text-gray-400">{{ __('Cash received in period') }}</div>
                <div class="mt-2 text-2xl font-semibold">{{ number_format($reportData['cash_received_minor'] / 100, 2) }} {{ config('academico.currency_code', 'USD') }}</div>
                <div class="mt-1 text-xs text-gray-500">{{ __('Based on payment dates') }}</div>
            </x-filament::section>
            <x-filament::section>
                <div class="text-sm text-gray-500 dark:text-gray-400">{{ __('Cash refunded in period') }}</div>
                <div class="mt-2 text-2xl font-semibold">{{ number_format($reportData['cash_refunded_minor'] / 100, 2) }} {{ config('academico.currency_code', 'USD') }}</div>
                <div class="mt-1 text-xs text-gray-500">{{ __('Recorded refund dates') }}</div>
            </x-filament::section>
            <x-filament::section>
                <div class="text-sm text-gray-500 dark:text-gray-400">{{ __('Net cash movement in period') }}</div>
                <div class="mt-2 text-2xl font-semibold">{{ number_format($reportData['net_cash_minor'] / 100, 2) }} {{ config('academico.currency_code', 'USD') }}</div>
                <div class="mt-1 text-xs text-gray-500">{{ __('Cash received minus cash refunded') }}</div>
            </x-filament::section>
            <x-filament::section>
                <div class="text-sm text-gray-500 dark:text-gray-400">{{ __('Receivable on invoices issued in period') }}</div>
                <div class="mt-2 text-2xl font-semibold">{{ number_format($reportData['receivable_minor'] / 100, 2) }} {{ config('academico.currency_code', 'USD') }}</div>
                <div class="mt-1 text-xs text-gray-500">{{ __('Current outstanding balance of those invoices') }}</div>
            </x-filament::section>
            <x-filament::section>
                <div class="text-sm text-gray-500 dark:text-gray-400">{{ __('Net paid on invoices issued in period') }}</div>
                <div class="mt-2 text-2xl font-semibold">{{ number_format($reportData['invoice_net_paid_minor'] / 100, 2) }} {{ config('academico.currency_code', 'USD') }}</div>
                <div class="mt-1 text-xs text-gray-500">{{ __('All payments less refunds to date') }}</div>
            </x-filament::section>
        </div>

        <x-filament::section>
            <x-slot name="heading">{{ __('Credit operations') }}</x-slot>
            <div class="grid grid-cols-2 gap-4 xl:grid-cols-4">
                <div>
                    <div class="text-sm text-gray-500">{{ __('Credits granted') }}</div>
                    <div class="mt-1 text-xl font-semibold">{{ number_format($reportData['credits_granted'], 2) }}</div>
                </div>
                <div>
                    <div class="text-sm text-gray-500">{{ __('Gift credits') }}</div>
                    <div class="mt-1 text-xl font-semibold">{{ number_format($reportData['credits_gifted'], 2) }}</div>
                </div>
                <div>
                    <div class="text-sm text-gray-500">{{ __('Credits consumed') }}</div>
                    <div class="mt-1 text-xl font-semibold">{{ number_format($reportData['credits_consumed'], 2) }}</div>
                </div>
                <div>
                    <div class="text-sm text-gray-500">{{ __('Current outstanding credit balance') }}</div>
                    <div class="mt-1 text-xl font-semibold">{{ number_format($reportData['current_credit_balance'], 2) }}</div>
                </div>
            </div>
            <p class="mt-4 text-xs text-gray-500">{{ __('Credit grants and consumption are quantities, not currency. Current balance is a live snapshot and is not restricted to the selected date range.') }}</p>
        </x-filament::section>

        <x-filament::section>
            <x-slot name="heading">{{ __('Course credit overview') }}</x-slot>
            <div class="overflow-x-auto">
                <table class="w-full text-sm text-left">
                    <thead class="bg-gray-50 text-xs uppercase dark:bg-gray-700">
                        <tr>
                            <th class="px-4 py-3">{{ __('Course') }}</th>
                            <th class="px-4 py-3 text-right">{{ __('Students') }}</th>
                            <th class="px-4 py-3 text-right">{{ __('Credits consumed in period') }}</th>
                            <th class="px-4 py-3 text-right">{{ __('Current credit balance') }}</th>
                        </tr>
                    </thead>
                    <tbody>
                        @forelse($reportData['course_rows'] as $row)
                            <tr class="border-b dark:border-gray-600">
                                <td class="px-4 py-3 font-medium">{{ $row['course'] }}</td>
                                <td class="px-4 py-3 text-right">{{ $row['students'] }}</td>
                                <td class="px-4 py-3 text-right">{{ number_format($row['consumed'], 2) }}</td>
                                <td class="px-4 py-3 text-right">{{ number_format($row['balance'], 2) }}</td>
                            </tr>
                        @empty
                            <tr><td colspan="4" class="px-4 py-6 text-center text-gray-500">{{ __('No credit accounts found.') }}</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </x-filament::section>

        <x-filament::section>
            <x-slot name="heading">{{ __('Credit transaction breakdown') }}</x-slot>
            <div class="overflow-x-auto">
                <table class="w-full text-sm text-left">
                    <thead class="bg-gray-50 text-xs uppercase dark:bg-gray-700">
                        <tr>
                            <th class="px-4 py-3">{{ __('Transaction type') }}</th>
                            <th class="px-4 py-3 text-right">{{ __('Granted') }}</th>
                            <th class="px-4 py-3 text-right">{{ __('Consumed / reversed') }}</th>
                        </tr>
                    </thead>
                    <tbody>
                        @forelse($reportData['credit_type_rows'] as $row)
                            <tr class="border-b dark:border-gray-600">
                                <td class="px-4 py-3 font-medium">{{ __(str_replace('_', ' ', ucfirst($row['type']))) }}</td>
                                <td class="px-4 py-3 text-right">{{ number_format($row['granted'], 2) }}</td>
                                <td class="px-4 py-3 text-right">{{ number_format($row['consumed'], 2) }}</td>
                            </tr>
                        @empty
                            <tr><td colspan="3" class="px-4 py-6 text-center text-gray-500">{{ __('No credit transactions found for this period.') }}</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </x-filament::section>
    @else
        <x-filament::section>
            <p class="text-sm text-gray-500">{{ __('Choose a valid date range to view business data.') }}</p>
        </x-filament::section>
    @endif
</x-filament-panels::page>
