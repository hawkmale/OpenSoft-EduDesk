<?php

namespace Tests\Feature;

use App\Models\Course;
use App\Models\CreditPackage;
use App\Models\InvoiceType;
use App\Models\Payment;
use App\Models\Student;
use App\Services\CreditLedgerService;
use App\Services\CreditPackageSaleService;
use App\Services\PaymentRefundService;
use LogicException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class CreditPackageSaleTest extends TestCase
{
    use RefreshDatabase;

    private function createPackageInvoice(): array
    {
        config(['invoicing.accounting_enabled' => true]);

        $student = Student::factory()->create();
        $course = Course::factory()->create();
        $package = CreditPackage::query()->create([
            'name' => 'Twenty Lesson Pack',
            'credits' => '20.00',
            'price_minor' => 250000,
            'validity_days' => 180,
            'is_active' => true,
        ]);

        DB::table('credit_accounts')->insert([
            'student_id' => $student->id,
            'course_id' => $course->id,
            'balance' => '0.00',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        InvoiceType::factory()->create(['name' => 'EDU']);

        $invoice = app(CreditPackageSaleService::class)->createInvoice(
            $student,
            $course,
            $package,
            'Term package',
        );

        return [$student, $course, $package, $invoice];
    }

    public function test_package_invoice_does_not_grant_credits_until_fully_paid(): void
    {
        [$student, $course, $package, $invoice] = $this->createPackageInvoice();

        Payment::factory()->create([
            'invoice_id' => $invoice->id,
            'value' => 125000,
        ]);

        $this->assertSame('partially_paid', $invoice->fresh()->status);
        $this->assertSame('0.00', app(CreditLedgerService::class)->balance($student, $course));
        $this->assertDatabaseHas('credit_package_sales', [
            'invoice_id' => $invoice->id,
            'status' => 'pending',
        ]);

        Payment::factory()->create([
            'invoice_id' => $invoice->id,
            'value' => 125000,
        ]);

        $this->assertSame('paid', $invoice->fresh()->status);
        $this->assertSame('20.00', app(CreditLedgerService::class)->balance($student, $course));
        $this->assertDatabaseHas('credit_package_sales', [
            'invoice_id' => $invoice->id,
            'status' => 'credited',
        ]);
        $this->assertDatabaseCount('credit_transactions', 1);
    }

    public function test_invoice_uses_the_original_package_snapshot_even_if_package_is_later_changed_and_disabled(): void
    {
        [$student, $course, $package, $invoice] = $this->createPackageInvoice();

        $package->update([
            'name' => 'Renamed and disabled',
            'credits' => '5.00',
            'price_minor' => 999999,
            'is_active' => false,
        ]);

        Payment::factory()->create([
            'invoice_id' => $invoice->id,
            'value' => 250000,
        ]);

        $this->assertSame('20.00', app(CreditLedgerService::class)->balance($student, $course));
        $this->assertDatabaseHas('credit_transactions', [
            'type' => 'purchase',
            'quantity' => '20.00',
            'package_name_snapshot' => 'Twenty Lesson Pack',
            'package_price_minor' => 250000,
        ]);
    }

    public function test_repeated_paid_invoice_sync_does_not_double_grant_credits(): void
    {
        [$student, $course, $package, $invoice] = $this->createPackageInvoice();

        Payment::factory()->create([
            'invoice_id' => $invoice->id,
            'value' => 250000,
        ]);

        app(\App\Services\CreditPackageSaleService::class)->syncInvoice($invoice->fresh());
        app(\App\Services\CreditPackageSaleService::class)->syncInvoice($invoice->fresh());

        $this->assertSame('20.00', app(CreditLedgerService::class)->balance($student, $course));
        $this->assertDatabaseCount('credit_transactions', 1);
    }

    public function test_a_manually_reversed_package_sale_is_not_regranted_by_later_invoice_sync(): void
    {
        [$student, $course, $package, $invoice] = $this->createPackageInvoice();

        Payment::factory()->create([
            'invoice_id' => $invoice->id,
            'value' => 250000,
        ]);

        $sale = DB::table('credit_package_sales')->where('invoice_id', $invoice->id)->first();
        app(CreditLedgerService::class)->reverse(
            (int) $sale->credit_transaction_id,
            'package-sale-reversal:'.$sale->id,
            'Approved package credit reversal',
        );
        DB::table('credit_package_sales')->where('id', $sale->id)->update(['status' => 'reversed']);

        app(CreditPackageSaleService::class)->syncInvoice($invoice->fresh());

        $this->assertSame('0.00', app(CreditLedgerService::class)->balance($student, $course));
        $this->assertDatabaseCount('credit_transactions', 2);
        $this->assertDatabaseHas('credit_package_sales', [
            'id' => $sale->id,
            'status' => 'reversed',
        ]);
    }

    public function test_invoice_cancelled_before_payment_never_grants_credits(): void
    {
        [$student, $course, $package, $invoice] = $this->createPackageInvoice();

        $invoice->cancel();

        $this->assertDatabaseHas('credit_package_sales', [
            'invoice_id' => $invoice->id,
            'status' => 'cancelled',
        ]);

        // Even an accidental later status edit must not revive a cancelled sale.
        $invoice->update(['status' => 'paid']);

        $this->assertSame('0.00', app(CreditLedgerService::class)->balance($student, $course));
        $this->assertDatabaseCount('credit_transactions', 0);
        $this->assertDatabaseHas('credit_package_sales', [
            'invoice_id' => $invoice->id,
            'status' => 'cancelled',
        ]);
    }

    public function test_partial_cash_refund_preserves_payment_and_recalculates_invoice_balance(): void
    {
        [$student, $course, $package, $invoice] = $this->createPackageInvoice();

        $payment = Payment::factory()->create([
            'invoice_id' => $invoice->id,
            'value' => 250000,
        ]);

        $refund = app(PaymentRefundService::class)->record(
            $payment,
            '5.00',
            'Customer canceled part of the package',
            'Bank transfer',
            'BANK-REF-001',
            now()->toDateString(),
            'refund-test-partial-1',
        );

        $this->assertSame(500, $refund->amount_minor);
        $this->assertDatabaseHas('payments', ['id' => $payment->id, 'value' => 250000]);
        $this->assertSame(249500, $invoice->fresh()->paidInCents());
        $this->assertSame(500, $invoice->fresh()->remainingInCents());
        $this->assertSame('partially_paid', $invoice->fresh()->status);
        $this->assertDatabaseHas('credit_package_sales', [
            'invoice_id' => $invoice->id,
            'status' => 'review_required',
        ]);
        $this->assertSame('20.00', app(CreditLedgerService::class)->balance($student, $course));
    }

    public function test_full_refund_marks_invoice_unpaid_and_keeps_original_payment_and_credit_history(): void
    {
        [$student, $course, $package, $invoice] = $this->createPackageInvoice();
        $payment = Payment::factory()->create([
            'invoice_id' => $invoice->id,
            'value' => 250000,
        ]);

        app(PaymentRefundService::class)->record(
            $payment,
            '2500.00',
            'Full package cancellation refund',
            'Bank transfer',
            'BANK-REF-ALL',
            now()->toDateString(),
            'refund-full-package',
        );

        $this->assertSame('unpaid', $invoice->fresh()->status);
        $this->assertSame(0, $invoice->fresh()->paidInCents());
        $this->assertSame(250000, $invoice->fresh()->remainingInCents());
        $this->assertDatabaseHas('payments', ['id' => $payment->id, 'value' => 250000]);
        $this->assertDatabaseHas('credit_package_sales', [
            'invoice_id' => $invoice->id,
            'status' => 'review_required',
        ]);
        $this->assertSame('20.00', app(CreditLedgerService::class)->balance($student, $course));
    }

    public function test_refund_idempotency_prevents_duplicate_cash_refund_records(): void
    {
        [$student, $course, $package, $invoice] = $this->createPackageInvoice();
        $payment = Payment::factory()->create([
            'invoice_id' => $invoice->id,
            'value' => 250000,
        ]);

        $service = app(PaymentRefundService::class);
        $first = $service->record($payment, '10.00', 'Duplicate request protection', idempotencyKey: 'refund-idempotency-1');
        $second = $service->record($payment, '10.00', 'Duplicate request protection', idempotencyKey: 'refund-idempotency-1');

        $this->assertSame($first->id, $second->id);
        $this->assertDatabaseCount('payment_refunds', 1);
        $this->assertSame(249000, $invoice->fresh()->paidInCents());
    }

    public function test_refund_cannot_exceed_unrefunded_payment_amount(): void
    {
        [, , , $invoice] = $this->createPackageInvoice();
        $payment = Payment::factory()->create([
            'invoice_id' => $invoice->id,
            'value' => 250000,
        ]);

        app(PaymentRefundService::class)->record($payment, '2000.00', 'Initial partial refund', idempotencyKey: 'refund-limit-1');

        $this->expectException(LogicException::class);
        app(PaymentRefundService::class)->record($payment, '501.00', 'Exceeds the remaining payment', idempotencyKey: 'refund-limit-2');
    }

    public function test_removing_payment_after_credit_issuance_opens_review_without_silent_reversal(): void
    {
        [$student, $course, $package, $invoice] = $this->createPackageInvoice();

        $payment = Payment::factory()->create([
            'invoice_id' => $invoice->id,
            'value' => 250000,
        ]);

        $this->assertSame('20.00', app(CreditLedgerService::class)->balance($student, $course));

        $payment->delete();

        $this->assertSame('unpaid', $invoice->fresh()->status);
        $this->assertSame('20.00', app(CreditLedgerService::class)->balance($student, $course));
        $this->assertDatabaseHas('credit_package_sales', [
            'invoice_id' => $invoice->id,
            'status' => 'review_required',
        ]);
        $this->assertDatabaseCount('credit_transactions', 1);
    }
}
