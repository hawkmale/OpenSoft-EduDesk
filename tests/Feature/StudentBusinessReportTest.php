<?php

namespace Tests\Feature;

use App\Models\Course;
use App\Models\CreditPackage;
use App\Models\InvoiceType;
use App\Models\Payment;
use App\Models\Student;
use App\Services\CreditLedgerService;
use App\Services\CreditPackageSaleService;
use App\Services\StudentBusinessReportService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class StudentBusinessReportTest extends TestCase
{
    use RefreshDatabase;

    public function test_student_report_separates_invoice_cash_and_credit_units(): void
    {
        config(['invoicing.accounting_enabled' => true]);
        $student = Student::factory()->create();
        $course = Course::factory()->create();
        $package = CreditPackage::query()->create([
            'name' => 'Ten Lesson Pack',
            'credits' => '10.00',
            'price_minor' => 150000,
            'validity_days' => null,
            'is_active' => true,
        ]);
        InvoiceType::factory()->create(['name' => 'EDU']);

        $invoice = app(CreditPackageSaleService::class)->createInvoice($student, $course, $package);
        Payment::factory()->create(['invoice_id' => $invoice->id, 'value' => 150000]);

        $ledger = app(CreditLedgerService::class);
        $ledger->grant($student, $course, '2.50', 'gift', 'student-report-gift');
        $ledger->consume($student, $course, '3.00', 'student-report-consume');

        $report = app(StudentBusinessReportService::class)->summarize($student->id);

        $this->assertSame(150000, $report['issued_minor']);
        $this->assertSame(150000, $report['cash_received_minor']);
        $this->assertSame(0, $report['cash_refunded_minor']);
        $this->assertSame(0, $report['receivable_minor']);
        $this->assertSame(10.0, $report['credits_purchased']);
        $this->assertSame(2.5, $report['credits_gifted']);
        $this->assertSame(3.0, $report['credits_consumed']);
        $this->assertSame(9.5, $report['current_credit_balance']);
        $this->assertSame(1, $report['package_sales_count']);
    }

    public function test_student_report_handles_a_student_without_enrollments_invoices_or_credit_accounts(): void
    {
        $student = Student::factory()->create();

        $report = app(StudentBusinessReportService::class)->summarize($student->id);

        $this->assertSame(0, $report['invoice_count']);
        $this->assertSame(0, $report['issued_minor']);
        $this->assertSame(0, $report['cash_received_minor']);
        $this->assertSame(0, $report['enrollments_total']);
        $this->assertSame(0.0, $report['current_credit_balance']);
        $this->assertSame([], $report['course_rows']);
    }
}
