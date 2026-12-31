<?php

namespace App\Services;

use App\Models\Enrollment;
use App\Models\Student;
use Illuminate\Support\Facades\DB;

class StudentBusinessReportService
{
    /**
     * Summarize one student's billed money, cash movement, enrollment history,
     * and course credit position. Monetary figures are integer minor units.
     *
     * @return array<string, mixed>
     */
    public function summarize(int $studentId): array
    {
        $student = Student::query()->findOrFail($studentId);

        $enrollmentIds = DB::table('enrollments')
            ->where('student_id', $student->id)
            ->pluck('id');

        $packageSales = DB::table('credit_package_sales')
            ->where('student_id', $student->id)
            ->get();

        $packageInvoiceDetailIds = $packageSales->pluck('invoice_detail_id');
        $enrollmentInvoiceLines = $enrollmentIds->isEmpty()
            ? collect()
            : DB::table('invoice_details')
                ->where('product_type', Enrollment::class)
                ->whereIn('product_id', $enrollmentIds)
                ->whereNull('deleted_at')
                ->get(['id', 'invoice_id']);

        $studentInvoiceDetailIds = $packageInvoiceDetailIds
            ->merge($enrollmentInvoiceLines->pluck('id'))
            ->unique()
            ->values();
        $invoiceIds = $packageSales->pluck('invoice_id')
            ->merge($enrollmentInvoiceLines->pluck('invoice_id'))
            ->unique()
            ->values();

        $invoiceRows = collect();
        if ($invoiceIds->isNotEmpty() && $studentInvoiceDetailIds->isNotEmpty()) {
            $lineTotals = DB::table('invoice_details')
                ->select('invoice_id')
                ->selectRaw('SUM(ROUND(price * quantity) + ROUND(ROUND(price * quantity) * COALESCE(tax_rate, 0) / 100)) AS total_minor')
                ->whereNull('deleted_at')
                ->groupBy('invoice_id');

            $studentLineTotals = DB::table('invoice_details')
                ->select('invoice_id')
                ->selectRaw('SUM(ROUND(price * quantity) + ROUND(ROUND(price * quantity) * COALESCE(tax_rate, 0) / 100)) AS student_total_minor')
                ->whereIn('id', $studentInvoiceDetailIds)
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
                ->leftJoinSub($studentLineTotals, 'student_lines', fn ($join) => $join->on('student_lines.invoice_id', '=', 'invoices.id'))
                ->leftJoinSub($paymentTotals, 'payments', fn ($join) => $join->on('payments.invoice_id', '=', 'invoices.id'))
                ->leftJoinSub($refundTotals, 'refunds', fn ($join) => $join->on('refunds.invoice_id', '=', 'invoices.id'))
                ->whereIn('invoices.id', $invoiceIds)
                ->whereNull('invoices.deleted_at')
                ->where('invoices.status', '<>', 'cancelled')
                ->get([
                    'invoices.id',
                    'invoices.status',
                    'lines.total_minor',
                    'student_lines.student_total_minor',
                    'payments.paid_minor',
                    'refunds.refunded_minor',
                ]);
        }

        $issuedMinor = (int) $invoiceRows->sum(fn ($row): int => (int) ($row->student_total_minor ?? 0));
        $cashReceivedMinor = (int) $invoiceRows->sum(function ($row): int {
            $invoiceTotal = (int) ($row->total_minor ?? 0);
            $studentTotal = (int) ($row->student_total_minor ?? 0);

            return $invoiceTotal > 0
                ? (int) round((int) ($row->paid_minor ?? 0) * $studentTotal / $invoiceTotal)
                : 0;
        });
        $cashRefundedMinor = (int) $invoiceRows->sum(function ($row): int {
            $invoiceTotal = (int) ($row->total_minor ?? 0);
            $studentTotal = (int) ($row->student_total_minor ?? 0);

            return $invoiceTotal > 0
                ? (int) round((int) ($row->refunded_minor ?? 0) * $studentTotal / $invoiceTotal)
                : 0;
        });
        $netPaidMinor = $cashReceivedMinor - $cashRefundedMinor;
        $receivableMinor = (int) $invoiceRows->sum(function ($row): int {
            $invoiceTotal = (int) ($row->total_minor ?? 0);
            $studentTotal = (int) ($row->student_total_minor ?? 0);
            if ($invoiceTotal <= 0) {
                return 0;
            }

            $allocatedPaid = (int) round((int) ($row->paid_minor ?? 0) * $studentTotal / $invoiceTotal);
            $allocatedRefund = (int) round((int) ($row->refunded_minor ?? 0) * $studentTotal / $invoiceTotal);

            return max(0, $studentTotal - $allocatedPaid + $allocatedRefund);
        });

        $enrollmentStats = DB::table('enrollments')
            ->where('student_id', $student->id)
            ->selectRaw('COUNT(*) AS total')
            ->selectRaw('SUM(CASE WHEN status_id IN (1, 2) THEN 1 ELSE 0 END) AS active')
            ->selectRaw('MIN(created_at) AS first_enrolled_at')
            ->selectRaw('MAX(created_at) AS last_enrolled_at')
            ->first();

        $creditSummary = DB::table('credit_transactions as transactions')
            ->leftJoin('credit_transactions as original', 'original.id', '=', 'transactions.reversal_of_id')
            ->join('credit_accounts as accounts', 'accounts.id', '=', 'transactions.credit_account_id')
            ->where('accounts.student_id', $student->id)
            ->selectRaw("SUM(CASE WHEN transactions.type = 'purchase' THEN transactions.quantity WHEN transactions.type = 'reversal' AND original.type = 'purchase' THEN -transactions.quantity ELSE 0 END) AS purchased")
            ->selectRaw("SUM(CASE WHEN transactions.type = 'gift' THEN transactions.quantity WHEN transactions.type = 'reversal' AND original.type = 'gift' THEN -transactions.quantity ELSE 0 END) AS gifted")
            ->selectRaw("SUM(CASE WHEN transactions.type = 'consume' THEN -transactions.quantity WHEN transactions.type = 'reversal' AND original.type = 'consume' THEN -transactions.quantity ELSE 0 END) AS consumed")
            ->selectRaw("SUM(CASE WHEN transactions.type = 'transfer_in' THEN transactions.quantity WHEN transactions.type = 'reversal' AND original.type = 'transfer_in' THEN -transactions.quantity ELSE 0 END) AS transferred_in")
            ->selectRaw("SUM(CASE WHEN transactions.type = 'transfer_out' THEN -transactions.quantity WHEN transactions.type = 'reversal' AND original.type = 'transfer_out' THEN -transactions.quantity ELSE 0 END) AS transferred_out")
            ->selectRaw("SUM(CASE WHEN transactions.type = 'adjustment' THEN transactions.quantity WHEN transactions.type = 'reversal' AND original.type = 'adjustment' THEN -transactions.quantity ELSE 0 END) AS adjusted")
            ->first();

        $courseRows = DB::table('credit_accounts as accounts')
            ->join('courses', 'courses.id', '=', 'accounts.course_id')
            ->where('accounts.student_id', $student->id)
            ->orderBy('courses.name')
            ->get([
                'courses.name as course',
                'accounts.balance',
            ])
            ->map(fn ($row): array => [
                'course' => $row->course,
                'balance' => (float) $row->balance,
            ])
            ->all();

        return [
            'student_id' => (int) $student->id,
            'student_name' => $student->name,
            'invoice_count' => $invoiceRows->count(),
            'issued_minor' => $issuedMinor,
            'cash_received_minor' => $cashReceivedMinor,
            'cash_refunded_minor' => $cashRefundedMinor,
            'net_paid_minor' => $netPaidMinor,
            'receivable_minor' => $receivableMinor,
            'enrollments_total' => (int) ($enrollmentStats->total ?? 0),
            'enrollments_active' => (int) ($enrollmentStats->active ?? 0),
            'first_enrolled_at' => $enrollmentStats->first_enrolled_at,
            'last_enrolled_at' => $enrollmentStats->last_enrolled_at,
            'package_sales_count' => $packageSales->whereNotNull('credit_transaction_id')->count(),
            'package_credits_issued' => (float) $packageSales->whereNotNull('credit_transaction_id')->sum('credits_snapshot'),
            'credits_purchased' => (float) ($creditSummary->purchased ?? 0),
            'credits_gifted' => (float) ($creditSummary->gifted ?? 0),
            'credits_consumed' => (float) ($creditSummary->consumed ?? 0),
            'credits_transferred_in' => (float) ($creditSummary->transferred_in ?? 0),
            'credits_transferred_out' => (float) ($creditSummary->transferred_out ?? 0),
            'credits_adjusted' => (float) ($creditSummary->adjusted ?? 0),
            'current_credit_balance' => (float) DB::table('credit_accounts')->where('student_id', $student->id)->sum('balance'),
            'course_rows' => $courseRows,
        ];
    }
}
