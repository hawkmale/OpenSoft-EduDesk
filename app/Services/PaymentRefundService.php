<?php

namespace App\Services;

use App\Models\Invoice;
use App\Models\Payment;
use App\Models\PaymentRefund;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;
use LogicException;

class PaymentRefundService
{
    /**
     * Record a cash refund without changing or deleting the original payment.
     * The amount is supplied in major currency units (for example, "25.00").
     */
    public function record(
        Payment $payment,
        string|int|float $amount,
        string $reason,
        ?string $refundMethod = null,
        ?string $reference = null,
        ?string $date = null,
        ?string $idempotencyKey = null,
    ): PaymentRefund {
        $amountMinor = $this->toMinorUnits($amount);

        if ($amountMinor <= 0) {
            throw new InvalidArgumentException('Refund amount must be greater than zero.');
        }

        if (mb_strlen(trim($reason)) < 5) {
            throw new InvalidArgumentException('A refund reason of at least five characters is required.');
        }

        return DB::transaction(function () use ($payment, $amountMinor, $reason, $refundMethod, $reference, $date, $idempotencyKey): PaymentRefund {
            $lockedPayment = Payment::query()->lockForUpdate()->findOrFail($payment->id);
            $invoice = Invoice::query()->lockForUpdate()->findOrFail($lockedPayment->invoice_id);
            $key = $idempotencyKey ?: 'payment-refund:'.Str::uuid();

            $existing = PaymentRefund::query()->where('idempotency_key', $key)->first();

            if ($existing) {
                if ((int) $existing->payment_id !== (int) $lockedPayment->id
                    || (int) $existing->amount_minor !== $amountMinor) {
                    throw new LogicException('This refund idempotency key was already used for a different refund.');
                }

                return $existing;
            }

            $alreadyRefunded = (int) PaymentRefund::query()
                ->where('payment_id', $lockedPayment->id)
                ->sum('amount_minor');
            $availableToRefund = $lockedPayment->valueInCents() - $alreadyRefunded;

            if ($amountMinor > $availableToRefund) {
                throw new LogicException('The refund amount exceeds the unrefunded amount of this payment.');
            }

            $refund = PaymentRefund::query()->create([
                'payment_id' => $lockedPayment->id,
                'invoice_id' => $invoice->id,
                'amount_minor' => $amountMinor,
                'date' => $date ?: now()->toDateString(),
                'refund_method' => $refundMethod,
                'reference' => $reference,
                'reason' => trim($reason),
                'operator_id' => auth()->id(),
                'idempotency_key' => $key,
            ]);

            $invoice->refreshStatus();
            app(CreditPackageSaleService::class)->syncInvoice($invoice->fresh());

            return $refund;
        }, 3);
    }

    private function toMinorUnits(string|int|float $amount): int
    {
        $value = trim((string) $amount);

        if (! preg_match('/^\d{1,10}(?:\.\d{1,2})?$/', $value)) {
            throw new InvalidArgumentException('Refund amount must be a positive amount with at most two decimal places.');
        }

        [$whole, $fraction] = array_pad(explode('.', $value, 2), 2, '0');

        return ((int) $whole * 100) + (int) str_pad($fraction, 2, '0');
    }
}
