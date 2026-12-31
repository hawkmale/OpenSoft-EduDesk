<x-filament-panels::page>
    <div class="grid grid-cols-1 gap-6 xl:grid-cols-3">
        <div class="xl:col-span-1 space-y-6">
            <x-filament::section>
                <x-slot name="heading">{{ __('Student credit account') }}</x-slot>
                <div class="space-y-4">
                    <div>
                        <label class="mb-1 block text-sm font-medium">{{ __('Student') }}</label>
                        <select wire:model.live="studentId" class="w-full rounded-lg border-gray-300 dark:border-gray-600 dark:bg-gray-800">
                            <option value="">{{ __('Select a student') }}</option>
                            @foreach($students as $student)
                                <option value="{{ $student->id }}">{{ $student->name }} (ID: {{ $student->id }})</option>
                            @endforeach
                        </select>
                        @error('studentId') <p class="mt-1 text-sm text-danger-600">{{ $message }}</p> @enderror
                    </div>
                    <div>
                        <label class="mb-1 block text-sm font-medium">{{ __('Course') }}</label>
                        <select wire:model.live="courseId" class="w-full rounded-lg border-gray-300 dark:border-gray-600 dark:bg-gray-800">
                            <option value="">{{ __('Select a course') }}</option>
                            @foreach($courses as $course)
                                <option value="{{ $course->id }}">{{ $course->name }}</option>
                            @endforeach
                        </select>
                        @error('courseId') <p class="mt-1 text-sm text-danger-600">{{ $message }}</p> @enderror
                    </div>
                    @if($studentId && $courseId)
                        <div class="rounded-xl bg-gray-50 p-4 dark:bg-gray-800">
                            <p class="text-sm text-gray-500 dark:text-gray-400">{{ __('Available credits') }}</p>
                            <p class="mt-1 text-3xl font-semibold tabular-nums">{{ $account?->balance ?? '0.00' }}</p>
                            <p class="mt-1 text-xs text-gray-500">{{ __('Credits are tracked separately for each student and course.') }}</p>
                        </div>
                    @endif
                </div>
            </x-filament::section>

            @if($studentId && $courseId)
                <x-filament::section>
                    <x-slot name="heading">{{ __('Transfer credits to another student') }}</x-slot>
                    <form wire:submit="transferCredits" class="space-y-3">
                        <div>
                            <label class="mb-1 block text-sm font-medium">{{ __('Receiving student') }}</label>
                            <select wire:model="transferToStudentId" class="w-full rounded-lg border-gray-300 dark:border-gray-600 dark:bg-gray-800">
                                <option value="">{{ __('Select receiving student') }}</option>
                                @foreach($students->where('id', '!=', $studentId) as $student)
                                    <option value="{{ $student->id }}">{{ $student->name }} (ID: {{ $student->id }})</option>
                                @endforeach
                            </select>
                            @error('transferToStudentId') <p class="mt-1 text-sm text-danger-600">{{ $message }}</p> @enderror
                        </div>
                        <div>
                            <label class="mb-1 block text-sm font-medium">{{ __('Credits to transfer') }}</label>
                            <input type="number" min="0.01" max="99999999.99" step="0.01" wire:model="transferQuantity" class="w-full rounded-lg border-gray-300 dark:border-gray-600 dark:bg-gray-800">
                            @error('transferQuantity') <p class="mt-1 text-sm text-danger-600">{{ $message }}</p> @enderror
                        </div>
                        <div>
                            <label class="mb-1 block text-sm font-medium">{{ __('Transfer reason / note') }}</label>
                            <textarea wire:model="transferNote" rows="2" maxlength="1000" class="w-full rounded-lg border-gray-300 dark:border-gray-600 dark:bg-gray-800"></textarea>
                            @error('transferNote') <p class="mt-1 text-sm text-danger-600">{{ $message }}</p> @enderror
                        </div>
                        <p class="text-xs text-gray-500">{{ __('The sender and receiver must be different students in this course. Both ledger entries are recorded together; a transfer cannot create credits.') }}</p>
                        <x-filament::button type="submit" :disabled="!$studentId || !$courseId" class="w-full">{{ __('Transfer credits') }}</x-filament::button>
                    </form>
                </x-filament::section>
            @endif

            <x-filament::section>
                <x-slot name="heading">{{ __('Record a credit transaction') }}</x-slot>
                <form wire:submit="saveTransaction" class="space-y-4">
                    <div>
                        <label class="mb-1 block text-sm font-medium">{{ __('Transaction type') }}</label>
                        <select wire:model.live="transactionType" class="w-full rounded-lg border-gray-300 dark:border-gray-600 dark:bg-gray-800">
                            <option value="purchase">{{ __('Purchase / top-up') }}</option>
                            <option value="gift">{{ __('Gift credits') }}</option>
                            <option value="adjustment">{{ __('Manual adjustment') }}</option>
                        </select>
                    </div>

                    @if($transactionType === 'adjustment')
                        <div>
                            <label class="mb-1 block text-sm font-medium">{{ __('Adjustment direction') }}</label>
                            <select wire:model="adjustmentDirection" class="w-full rounded-lg border-gray-300 dark:border-gray-600 dark:bg-gray-800">
                                <option value="add">{{ __('Increase balance') }}</option>
                                <option value="deduct">{{ __('Decrease balance') }}</option>
                            </select>
                        </div>
                    @endif

                    @if($transactionType === 'purchase' && $packages->isNotEmpty())
                        <div>
                            <label class="mb-1 block text-sm font-medium">{{ __('Credit package') }}</label>
                            <select wire:model.live="packageId" class="w-full rounded-lg border-gray-300 dark:border-gray-600 dark:bg-gray-800">
                                <option value="">{{ __('Select a package to create an invoice') }}</option>
                                @foreach($packages as $package)
                                    <option value="{{ $package->id }}">{{ $package->name }} — {{ $package->credits }} {{ __('credits') }} — {{ number_format($package->price_minor / 100, 2) }} {{ config('academico.currency_code', 'USD') }}</option>
                                @endforeach
                            </select>
                            @error('packageId') <p class="mt-1 text-sm text-danger-600">{{ $message }}</p> @enderror
                            <p class="mt-1 text-xs text-gray-500">{{ __('A package purchase creates an invoice. Credits are granted only after the invoice is fully paid.') }}</p>
                        </div>
                    @endif

                    <div>
                        <label class="mb-1 block text-sm font-medium">{{ __('Credits') }}</label>
                        <input type="number" min="0.01" max="99999999.99" step="0.01" wire:model="quantity" class="w-full rounded-lg border-gray-300 dark:border-gray-600 dark:bg-gray-800">
                        @error('quantity') <p class="mt-1 text-sm text-danger-600">{{ $message }}</p> @enderror
                    </div>

                    <div>
                        <label class="mb-1 block text-sm font-medium">{{ __('Note / reason') }}</label>
                        <textarea wire:model="note" rows="3" maxlength="1000" class="w-full rounded-lg border-gray-300 dark:border-gray-600 dark:bg-gray-800"></textarea>
                        @error('note') <p class="mt-1 text-sm text-danger-600">{{ $message }}</p> @enderror
                    </div>

                    @error('transactionType') <p class="text-sm text-danger-600">{{ $message }}</p> @enderror
                    @if($transactionType === 'purchase' && $packageId)
                        <x-filament::button type="button" wire:click="createPackageInvoice" wire:loading.attr="disabled" :disabled="!$studentId || !$courseId" class="w-full">
                            {{ __('Create invoice — credits after full payment') }}
                        </x-filament::button>
                    @elseif($transactionType === 'purchase')
                        <x-filament::button type="button" disabled class="w-full">
                            {{ __('Select a package first') }}
                        </x-filament::button>
                    @else
                        <x-filament::button type="submit" :disabled="!$studentId || !$courseId" class="w-full">
                            {{ __('Save transaction') }}
                        </x-filament::button>
                    @endif
                </form>
            </x-filament::section>
        </div>

        <div class="xl:col-span-2 space-y-6">
            @if($studentId && $courseId && $packageSales->isNotEmpty())
                <x-filament::section>
                    <x-slot name="heading">{{ __('Package invoices') }}</x-slot>
                    @if($packageSales->where('status', 'review_required')->isNotEmpty())
                        <div class="mb-4 rounded-lg border border-warning-300 bg-warning-50 p-3 text-sm text-warning-800 dark:border-warning-700 dark:bg-warning-950 dark:text-warning-200">
                            {{ __('One or more invoices were changed after credits were granted. Review the payment history and remaining credit balance before issuing any refund or reversal. No automatic credit reversal was made.') }}
                        </div>
                        <div class="mb-4">
                            <label class="mb-1 block text-sm font-medium">{{ __('Reason for credit reversal') }}</label>
                            <textarea wire:model="reviewReason" rows="2" maxlength="1000" class="w-full rounded-lg border-gray-300 dark:border-gray-600 dark:bg-gray-800"></textarea>
                            @error('reviewReason') <p class="mt-1 text-sm text-danger-600">{{ $message }}</p> @enderror
                            <p class="mt-1 text-xs text-gray-500">{{ __('A reversal is allowed only if the remaining balance can cover the original credit grant. It does not refund cash.') }}</p>
                        </div>
                    @endif
                    <div class="overflow-x-auto">
                        <table class="w-full text-left text-sm">
                            <thead class="border-b text-xs uppercase text-gray-500">
                                <tr>
                                    <th class="px-3 py-2">{{ __('Invoice') }}</th>
                                    <th class="px-3 py-2">{{ __('Package') }}</th>
                                    <th class="px-3 py-2">{{ __('Invoice status') }}</th>
                                    <th class="px-3 py-2">{{ __('Credit status') }}</th>
                                </tr>
                            </thead>
                            <tbody>
                                @foreach($packageSales as $sale)
                                    <tr class="border-b dark:border-gray-700">
                                        <td class="px-3 py-2">{{ $sale->invoice_reference ?: '—' }}</td>
                                        <td class="px-3 py-2">{{ $sale->package_name_snapshot }} ({{ $sale->credits_snapshot }})</td>
                                        <td class="px-3 py-2">{{ __(ucfirst(str_replace('_', ' ', $sale->invoice_status))) }}</td>
                                        <td class="px-3 py-2">
                                            <span class="{{ $sale->status === 'review_required' ? 'font-semibold text-warning-600' : ($sale->status === 'credited' ? 'text-success-600' : 'text-gray-500') }}">
                                                {{ __(ucfirst(str_replace('_', ' ', $sale->status))) }}
                                            </span>
                                            @if($sale->review_note)
                                                <p class="mt-1 text-xs text-gray-500">{{ $sale->review_note }}</p>
                                            @endif
                                            @if($sale->status === 'review_required')
                                                <x-filament::button size="xs" color="danger" class="mt-2" wire:click="reversePackageSale({{ $sale->id }})" wire:confirm="{{ __('Reverse this package credit grant? This does not refund the payment.') }}">
                                                    {{ __('Reverse credits') }}
                                                </x-filament::button>
                                            @endif
                                        </td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                </x-filament::section>
            @endif

            <x-filament::section>
                <x-slot name="heading">{{ __('Recent credit transactions') }}</x-slot>
                @if(!$studentId || !$courseId)
                    <p class="text-sm text-gray-500">{{ __('Select a student and course to view the credit ledger.') }}</p>
                @elseif($transactions->isEmpty())
                    <p class="text-sm text-gray-500">{{ __('No credit transactions recorded for this account.') }}</p>
                @else
                    <div class="overflow-x-auto">
                        <table class="w-full text-left text-sm">
                            <thead class="border-b text-xs uppercase text-gray-500">
                                <tr>
                                    <th class="px-3 py-3">{{ __('Date') }}</th>
                                    <th class="px-3 py-3">{{ __('Type') }}</th>
                                    <th class="px-3 py-3 text-right">{{ __('Change') }}</th>
                                    <th class="px-3 py-3 text-right">{{ __('Balance') }}</th>
                                    <th class="px-3 py-3">{{ __('Note') }}</th>
                                </tr>
                            </thead>
                            <tbody>
                                @foreach($transactions as $transaction)
                                    <tr class="border-b dark:border-gray-700">
                                        <td class="whitespace-nowrap px-3 py-3">{{ $transaction->created_at?->format('Y-m-d H:i') }}</td>
                                        <td class="px-3 py-3">
                                            {{ __(ucfirst(str_replace('_', ' ', $transaction->type))) }}
                                            @if($transaction->package_name_snapshot)
                                                <span class="block text-xs text-gray-500">{{ $transaction->package_name_snapshot }} · {{ number_format(($transaction->package_price_minor ?? 0) / 100, 2) }} {{ $transaction->package_currency_code }}</span>
                                            @endif
                                        </td>
                                        <td class="px-3 py-3 text-right font-medium tabular-nums {{ str_starts_with((string) $transaction->quantity, '-') ? 'text-danger-600' : 'text-success-600' }}">{{ $transaction->quantity }}</td>
                                        <td class="px-3 py-3 text-right tabular-nums">{{ $transaction->balance_after }}</td>
                                        <td class="max-w-xs px-3 py-3">{{ $transaction->note ?: '—' }}</td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                    <p class="mt-3 text-xs text-gray-500">{{ __('Showing the latest 50 transactions. Ledger entries are append-only.') }}</p>
                @endif
            </x-filament::section>
        </div>
    </div>
</x-filament-panels::page>
