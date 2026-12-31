<x-filament-panels::page>
    <x-filament::section>
        <x-slot name="heading">{{ __('Student business profile') }}</x-slot>
        <div class="max-w-xl">
            <label class="mb-1 block text-sm font-medium">{{ __('Student') }}</label>
            <select wire:model.live="studentId" class="w-full rounded-lg border-gray-300 dark:border-gray-600 dark:bg-gray-800">
                <option value="">{{ __('Select a student to analyze') }}</option>
                @foreach($students as $student)
                    <option value="{{ $student->id }}">{{ $student->name }} (ID: {{ $student->id }})</option>
                @endforeach
            </select>
        </div>
    </x-filament::section>

    @if(empty($reportData))
        <x-filament::section>
            <p class="text-sm text-gray-500">{{ __('Select a student to view their enrollment, invoice, cash, and credit history.') }}</p>
        </x-filament::section>
    @else
        <div class="grid grid-cols-1 gap-4 md:grid-cols-2 xl:grid-cols-4">
            <x-filament::section>
                <p class="text-sm text-gray-500">{{ __('Invoices issued') }}</p>
                <p class="mt-1 text-2xl font-semibold tabular-nums">{{ number_format($reportData['issued_minor'] / 100, 2) }}</p>
                <p class="text-xs text-gray-500">{{ __(':count active invoices', ['count' => $reportData['invoice_count']]) }}</p>
            </x-filament::section>
            <x-filament::section>
                <p class="text-sm text-gray-500">{{ __('Allocated net cash paid') }}</p>
                <p class="mt-1 text-2xl font-semibold tabular-nums">{{ number_format($reportData['net_paid_minor'] / 100, 2) }}</p>
                <p class="text-xs text-gray-500">{{ __('Pro-rata received :received · refunded :refunded', ['received' => number_format($reportData['cash_received_minor'] / 100, 2), 'refunded' => number_format($reportData['cash_refunded_minor'] / 100, 2)]) }}</p>
            </x-filament::section>
            <x-filament::section>
                <p class="text-sm text-gray-500">{{ __('Current receivable') }}</p>
                <p class="mt-1 text-2xl font-semibold tabular-nums">{{ number_format($reportData['receivable_minor'] / 100, 2) }}</p>
                <p class="text-xs text-gray-500">{{ __('Current pro-rata balance of linked invoice lines') }}</p>
            </x-filament::section>
            <x-filament::section>
                <p class="text-sm text-gray-500">{{ __('Current credit balance') }}</p>
                <p class="mt-1 text-2xl font-semibold tabular-nums">{{ number_format($reportData['current_credit_balance'], 2) }}</p>
                <p class="text-xs text-gray-500">{{ __('Across all course accounts') }}</p>
            </x-filament::section>
        </div>

        <div class="grid grid-cols-1 gap-6 xl:grid-cols-2">
            <x-filament::section>
                <x-slot name="heading">{{ __('Enrollment lifecycle') }}</x-slot>
                <dl class="grid grid-cols-2 gap-4 text-sm">
                    <div><dt class="text-gray-500">{{ __('Total enrollments') }}</dt><dd class="mt-1 text-xl font-semibold">{{ $reportData['enrollments_total'] }}</dd></div>
                    <div><dt class="text-gray-500">{{ __('Active / paid status') }}</dt><dd class="mt-1 text-xl font-semibold">{{ $reportData['enrollments_active'] }}</dd></div>
                    <div><dt class="text-gray-500">{{ __('First enrollment') }}</dt><dd class="mt-1">{{ $reportData['first_enrolled_at'] ?: '—' }}</dd></div>
                    <div><dt class="text-gray-500">{{ __('Latest enrollment') }}</dt><dd class="mt-1">{{ $reportData['last_enrolled_at'] ?: '—' }}</dd></div>
                </dl>
            </x-filament::section>

            <x-filament::section>
                <x-slot name="heading">{{ __('Credit activity') }}</x-slot>
                <dl class="grid grid-cols-2 gap-4 text-sm">
                    <div><dt class="text-gray-500">{{ __('Purchased credits') }}</dt><dd class="mt-1 text-xl font-semibold">{{ number_format($reportData['credits_purchased'], 2) }}</dd></div>
                    <div><dt class="text-gray-500">{{ __('Gift credits') }}</dt><dd class="mt-1 text-xl font-semibold">{{ number_format($reportData['credits_gifted'], 2) }}</dd></div>
                    <div><dt class="text-gray-500">{{ __('Net consumed credits') }}</dt><dd class="mt-1 text-xl font-semibold">{{ number_format($reportData['credits_consumed'], 2) }}</dd></div>
                    <div><dt class="text-gray-500">{{ __('Package sales credited') }}</dt><dd class="mt-1 text-xl font-semibold">{{ $reportData['package_sales_count'] }}</dd></div>
                    <div><dt class="text-gray-500">{{ __('Credits transferred in') }}</dt><dd class="mt-1">{{ number_format($reportData['credits_transferred_in'], 2) }}</dd></div>
                    <div><dt class="text-gray-500">{{ __('Credits transferred out') }}</dt><dd class="mt-1">{{ number_format($reportData['credits_transferred_out'], 2) }}</dd></div>
                    <div><dt class="text-gray-500">{{ __('Net adjustments') }}</dt><dd class="mt-1">{{ number_format($reportData['credits_adjusted'], 2) }}</dd></div>
                    <div><dt class="text-gray-500">{{ __('Gross package credits originally issued') }}</dt><dd class="mt-1">{{ number_format($reportData['package_credits_issued'], 2) }}</dd></div>
                </dl>
            </x-filament::section>
        </div>

        <x-filament::section>
            <x-slot name="heading">{{ __('Course credit balances') }}</x-slot>
            @if(empty($reportData['course_rows']))
                <p class="text-sm text-gray-500">{{ __('No course credit accounts.') }}</p>
            @else
                <div class="overflow-x-auto">
                    <table class="w-full text-left text-sm">
                        <thead class="border-b text-xs uppercase text-gray-500">
                            <tr><th class="px-3 py-2">{{ __('Course') }}</th><th class="px-3 py-2 text-right">{{ __('Current balance') }}</th></tr>
                        </thead>
                        <tbody>
                            @foreach($reportData['course_rows'] as $row)
                                <tr class="border-b dark:border-gray-700">
                                    <td class="px-3 py-3">{{ $row['course'] }}</td>
                                    <td class="px-3 py-3 text-right tabular-nums">{{ number_format($row['balance'], 2) }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @endif
        </x-filament::section>

        <p class="text-xs text-gray-500">{{ __('Invoice value includes only this student’s package-sale and enrollment lines. Cash received, refunds, and receivables on invoices shared with other products or students are allocated pro rata by line value; this is an estimate, not a payment allocation record. Credit quantities are separate from currency. Receivables and balances are current snapshots, not historical period-end values.') }}</p>
    @endif
</x-filament-panels::page>
