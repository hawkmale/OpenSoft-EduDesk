<?php

namespace App\Services;

use App\Models\Course;
use App\Models\CreditPackage;
use App\Models\Invoice;
use App\Models\InvoiceType;
use App\Models\Student;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use RuntimeException;

class CreditPackageSaleService
{
    public function createInvoice(Student $student, Course $course, CreditPackage $package, ?string $note = null): Invoice
    {
        if (! config('invoicing.accounting_enabled')) {
            throw new RuntimeException('Enable Accounting in institution settings before issuing package invoices.');
        }

        if (! $package->is_active) {
            throw new InvalidArgumentException('The selected credit package is not active.');
        }

        if ((int) $package->price_minor <= 0) {
            throw new InvalidArgumentException('A package invoice must have a positive price. Use gift credits for free credits.');
        }

        $enrolled = DB::table('enrollments')
            ->where('student_id', $student->id)
            ->where('course_id', $course->id)
            ->exists();

        if (! $enrolled && ! DB::table('credit_accounts')->where('student_id', $student->id)->where('course_id', $course->id)->exists()) {
            throw new InvalidArgumentException('The student must be enrolled in the selected course or already have a credit account.');
        }

        return DB::transaction(function () use ($student, $course, $package, $note): Invoice {
            $package = CreditPackage::query()->lockForUpdate()->findOrFail($package->id);

            if (! $package->is_active || (int) $package->price_minor <= 0) {
                throw new InvalidArgumentException('The selected package changed and is no longer available for purchase.');
            }

            $invoiceType = InvoiceType::query()->orderBy('id')->first();

            if (! $invoiceType) {
                throw new RuntimeException('Create an invoice type in Accounting settings before issuing package invoices.');
            }

            $invoice = Invoice::create([
                'invoice_type_id' => $invoiceType->id,
                'date' => now()->toDateString(),
                'client_name' => $student->name,
                'client_idnumber' => null,
                'client_email' => $student->email,
                'client_phone' => null,
            ]);

            $detail = $invoice->invoiceDetails()->create([
                'product_name' => $package->name,
                'product_code' => 'CREDIT-PACKAGE-'.$package->id,
                'product_id' => $package->id,
                'product_type' => CreditPackage::class,
                'quantity' => 1,
                'price' => $package->price_minor,
                'comment' => $note,
                'tax_rate' => 0,
            ]);

            DB::table('credit_package_sales')->insert([
                'invoice_id' => $invoice->id,
                'invoice_detail_id' => $detail->id,
                'credit_package_id' => $package->id,
                'student_id' => $student->id,
                'course_id' => $course->id,
                'package_name_snapshot' => $package->name,
                'credits_snapshot' => $package->credits,
                'price_minor_snapshot' => $package->price_minor,
                'currency_code_snapshot' => config('academico.currency_code', 'USD'),
                'status' => 'pending',
                'review_note' => null,
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            $invoice->setNumber();

            return $invoice->fresh();
        }, 3);
    }

    /**
     * Called whenever the invoice status changes. Credits are granted only after full payment.
     * A later payment deletion or invoice cancellation never silently edits the ledger: it opens a review state.
     */
    public function syncInvoice(Invoice $invoice): void
    {
        DB::transaction(function () use ($invoice): void {
            $lockedInvoice = Invoice::query()->lockForUpdate()->find($invoice->id);

            if (! $lockedInvoice) {
                return;
            }

            $sales = DB::table('credit_package_sales')
                ->where('invoice_id', $lockedInvoice->id)
                ->lockForUpdate()
                ->get();

            if ($sales->isEmpty()) {
                return;
            }

            if ($lockedInvoice->status === Invoice::STATUS_PAID) {
                foreach ($sales as $sale) {
                    if (in_array($sale->status, ['reversed', 'cancelled'], true)) {
                        continue;
                    }

                    if ($sale->status === 'credited') {
                        continue;
                    }

                    $student = Student::findOrFail($sale->student_id);
                    $course = Course::findOrFail($sale->course_id);

                    $transaction = app(CreditLedgerService::class)->grant(
                        $student,
                        $course,
                        (string) $sale->credits_snapshot,
                        'purchase',
                        'invoice-package-sale:'.$sale->invoice_detail_id,
                        'Paid invoice '.$lockedInvoice->invoice_reference,
                        (int) $sale->credit_package_id,
                        'invoice_package_sale',
                        (int) $sale->id,
                        [
                            'name' => $sale->package_name_snapshot,
                            'price_minor' => (int) $sale->price_minor_snapshot,
                            'currency_code' => $sale->currency_code_snapshot,
                        ],
                    );

                    DB::table('credit_package_sales')->where('id', $sale->id)->update([
                        'status' => 'credited',
                        'credit_transaction_id' => $transaction->id,
                        'review_note' => null,
                        'updated_at' => now(),
                    ]);
                }

                return;
            }

            foreach ($sales as $sale) {
                if ($sale->status === 'credited') {
                    DB::table('credit_package_sales')->where('id', $sale->id)->update([
                        'status' => 'review_required',
                        'review_note' => 'The invoice is no longer fully paid. Review the payment correction and credit balance; no automatic reversal was made.',
                        'updated_at' => now(),
                    ]);
                } elseif ($lockedInvoice->status === Invoice::STATUS_CANCELLED && $sale->status === 'pending') {
                    DB::table('credit_package_sales')->where('id', $sale->id)->update([
                        'status' => 'cancelled',
                        'review_note' => 'Invoice cancelled before credits were granted.',
                        'updated_at' => now(),
                    ]);
                }
            }
        }, 3);
    }
}
