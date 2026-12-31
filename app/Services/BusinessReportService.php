<?php

namespace App\Services;

use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

class BusinessReportService
{
    /**
     * Build a cash and credit summary. Monetary values are integer minor units,
     * matching Academico's invoice and payment storage.
     *
     * @return array<string, mixed>
     */
    public function summarize(string $from, string $to): array
    {
        $start = Carbon::parse($from)->startOfDay();
        $end = Carbon::parse($to)->endOfDay();

        if ($start->gt($end)) {
            throw new \InvalidArgumentException('The start date must not be after the end date.');
        }

        $lineTotals = DB::table('invoice_details')
            ->select('invoice_id')
            ->selectRaw('SUM(ROUND(price * quantity) + ROUND(ROUND(price * quantity) * COALESCE(tax_rate, 0) / 100)) AS total_minor')
            ->whereNull('deleted_at')
            ->groupBy('invoice_id');

        $paymentTotals = DB::table('payments')
            ->select('invoice_id')
            ->selectRaw('SUM(value) AS paid_minor')
            ->groupBy('invoice_id');

        $refundTotals = DB::table('payment_refunds')
            ->select('invoice_id')
            ->selectRaw('SUM(amount_minor) AS refunded_minor')
            ->groupBy('invoice_id');

        $invoiceRows = DB::table('invoices')
            ->leftJoinSub($lineTotals, 'lines', fn ($join) => $join->on('lines.invoice_id', '=', 'invoices.id'))
            ->leftJoinSub($paymentTotals, 'payments', fn ($join) => $join->on('payments.invoice_id', '=', 'invoices.id'))
            ->leftJoinSub($refundTotals, 'refunds', fn ($join) => $join->on('refunds.invoice_id', '=', 'invoices.id'))
            ->whereBetween('invoices.date', [$start->toDateString(), $end->toDateString()])
            ->whereNull('invoices.deleted_at')
            ->where('invoices.status', '<>', 'cancelled')
            ->get([
                'invoices.id',
                'invoices.status',
                'lines.total_minor',
                'payments.paid_minor',
                'refunds.refunded_minor',
            ]);

        $issuedMinor = (int) $invoiceRows->sum(fn ($row): int => (int) ($row->total_minor ?? 0));
        $invoiceNetPaidMinor = (int) $invoiceRows->sum(fn ($row): int => (int) ($row->paid_minor ?? 0) - (int) ($row->refunded_minor ?? 0));
        $receivableMinor = max(0, $issuedMinor - $invoiceNetPaidMinor);

        $cashReceivedMinor = (int) DB::table('payments')
            ->whereBetween('date', [$start->toDateString(), $end->toDateString()])
            ->sum('value');

        // Legacy payments may have no payment date; include their creation date as a fallback.
        $cashReceivedMinor += (int) DB::table('payments')
            ->whereNull('date')
            ->whereBetween('created_at', [$start, $end])
            ->sum('value');

        $cashRefundedMinor = (int) DB::table('payment_refunds')
            ->whereBetween('date', [$start->toDateString(), $end->toDateString()])
            ->sum('amount_minor');

        $creditRows = DB::table('credit_transactions')
            ->leftJoin('credit_transactions as original', 'original.id', '=', 'credit_transactions.reversal_of_id')
            ->whereBetween('credit_transactions.created_at', [$start, $end])
            ->select('credit_transactions.type')
            ->selectRaw('SUM(CASE WHEN credit_transactions.type <> \'reversal\' AND credit_transactions.quantity > 0 THEN credit_transactions.quantity ELSE 0 END) AS granted')
            ->selectRaw('SUM(CASE WHEN credit_transactions.type = \'consume\' THEN -credit_transactions.quantity WHEN credit_transactions.type = \'reversal\' AND original.type = \'consume\' THEN -credit_transactions.quantity ELSE 0 END) AS consumed')
            ->groupBy('credit_transactions.type')
            ->get();

        $granted = (float) $creditRows->sum('granted');
        $consumed = (float) $creditRows->sum('consumed');
        $gifted = (float) $creditRows->where('type', 'gift')->sum('granted');

        $courseRows = DB::table('credit_accounts')
            ->join('courses', 'courses.id', '=', 'credit_accounts.course_id')
            ->leftJoin('students', 'students.id', '=', 'credit_accounts.student_id')
            ->leftJoinSub(
                DB::table('credit_transactions')
                    ->leftJoin('credit_transactions as original', 'original.id', '=', 'credit_transactions.reversal_of_id')
                    ->whereBetween('credit_transactions.created_at', [$start, $end])
                    ->where(function ($query): void {
                        $query->where('credit_transactions.type', 'consume')
                            ->orWhere(function ($reversals): void {
                                $reversals->where('credit_transactions.type', 'reversal')
                                    ->where('original.type', 'consume');
                            });
                    })
                    ->select('credit_account_id')
                    ->selectRaw('SUM(CASE WHEN credit_transactions.type = \'consume\' THEN -credit_transactions.quantity ELSE -credit_transactions.quantity END) AS consumed')
                    ->groupBy('credit_account_id'),
                'usage',
                fn ($join) => $join->on('usage.credit_account_id', '=', 'credit_accounts.id')
            )
            ->groupBy('courses.id', 'courses.name')
            ->orderBy('courses.name')
            ->get([
                'courses.id',
                'courses.name',
                DB::raw('COUNT(DISTINCT credit_accounts.student_id) AS students'),
                DB::raw('SUM(credit_accounts.balance) AS balance'),
                DB::raw('SUM(COALESCE(usage.consumed, 0)) AS consumed'),
            ])
            ->map(fn ($row): array => [
                'course' => $row->name,
                'students' => (int) $row->students,
                'balance' => (float) $row->balance,
                'consumed' => (float) $row->consumed,
            ])
            ->all();

        return [
            'from' => $start->toDateString(),
            'to' => $end->toDateString(),
            'issued_minor' => $issuedMinor,
            'invoice_net_paid_minor' => $invoiceNetPaidMinor,
            'receivable_minor' => $receivableMinor,
            'cash_received_minor' => $cashReceivedMinor,
            'cash_refunded_minor' => $cashRefundedMinor,
            'net_cash_minor' => $cashReceivedMinor - $cashRefundedMinor,
            'credits_granted' => $granted,
            'credits_gifted' => $gifted,
            'credits_consumed' => $consumed,
            'current_credit_balance' => (float) DB::table('credit_accounts')->sum('balance'),
            'course_rows' => $courseRows,
            'credit_type_rows' => $creditRows->map(fn ($row): array => [
                'type' => $row->type,
                'granted' => (float) $row->granted,
                'consumed' => (float) $row->consumed,
            ])->all(),
        ];
    }
}
