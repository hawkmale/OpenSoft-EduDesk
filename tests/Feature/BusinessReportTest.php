<?php

namespace Tests\Feature;

use App\Models\Course;
use App\Models\CreditAccount;
use App\Models\Invoice;
use App\Models\InvoiceDetail;
use App\Models\Payment;
use App\Models\Student;
use App\Services\BusinessReportService;
use App\Services\CreditLedgerService;
use App\Services\PaymentRefundService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class BusinessReportTest extends TestCase
{
    use RefreshDatabase;

    public function test_financial_summary_separates_invoice_value_cash_received_and_refunds(): void
    {
        $invoice = Invoice::factory()->create(['date' => '2026-12-10']);
        InvoiceDetail::factory()->create([
            'invoice_id' => $invoice->id,
            'price' => 20000,
            'quantity' => 1,
            'tax_rate' => 0,
        ]);

        $payment = Payment::factory()->create([
            'invoice_id' => $invoice->id,
            'value' => 10000,
            'date' => '2026-12-12',
        ]);

        app(PaymentRefundService::class)->record(
            $payment,
            '20.00',
            'Partial refund for reporting test',
            'Bank transfer',
            'REPORT-REFUND-1',
            '2026-12-15',
            'business-report-refund-1',
        );

        $summary = app(BusinessReportService::class)->summarize('2026-12-01', '2026-12-31');

        $this->assertSame(20000, $summary['issued_minor']);
        $this->assertSame(8000, $summary['invoice_net_paid_minor']);
        $this->assertSame(12000, $summary['receivable_minor']);
        $this->assertSame(10000, $summary['cash_received_minor']);
        $this->assertSame(2000, $summary['cash_refunded_minor']);
        $this->assertSame(8000, $summary['net_cash_minor']);
    }

    public function test_credit_report_separates_gifts_consumption_and_live_balances(): void
    {
        $student = Student::factory()->create();
        $course = Course::factory()->create();
        DB::table('credit_accounts')->insert([
            'student_id' => $student->id,
            'course_id' => $course->id,
            'balance' => '0.00',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $ledger = app(CreditLedgerService::class);
        $ledger->grant($student, $course, '5.00', 'gift', 'report-gift-1', 'Promotional credits');
        $ledger->consume($student, $course, '1.00', 'report-consume-1', 'Attendance usage');

        $summary = app(BusinessReportService::class)->summarize(now()->startOfMonth()->toDateString(), now()->endOfMonth()->toDateString());

        $this->assertSame(5.0, $summary['credits_granted']);
        $this->assertSame(5.0, $summary['credits_gifted']);
        $this->assertSame(1.0, $summary['credits_consumed']);
        $this->assertSame(4.0, $summary['current_credit_balance']);
        $this->assertCount(1, $summary['course_rows']);
        $this->assertSame(4.0, $summary['course_rows'][0]['balance']);
        $this->assertSame(1.0, $summary['course_rows'][0]['consumed']);
    }

    public function test_reversed_consumption_is_not_counted_as_net_consumption(): void
    {
        $student = Student::factory()->create();
        $course = Course::factory()->create();
        DB::table('credit_accounts')->insert([
            'student_id' => $student->id,
            'course_id' => $course->id,
            'balance' => '0.00',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $ledger = app(CreditLedgerService::class);
        $ledger->grant($student, $course, '5.00', 'gift', 'report-reversal-gift', 'Seed credits');
        $consumption = $ledger->consume($student, $course, '1.00', 'report-reversal-consume', 'Corrected attendance');
        $ledger->reverse((int) $consumption->id, 'report-reversal-consume-undo', 'Attendance corrected');

        $summary = app(BusinessReportService::class)->summarize(now()->startOfMonth()->toDateString(), now()->endOfMonth()->toDateString());

        $this->assertSame(0.0, $summary['credits_consumed']);
        $this->assertSame(5.0, $summary['current_credit_balance']);
        $this->assertSame(0.0, $summary['course_rows'][0]['consumed']);
    }

    public function test_report_rejects_a_start_date_after_the_end_date(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        app(BusinessReportService::class)->summarize('2026-12-31', '2026-12-01');
    }
}
