<?php

namespace Tests\Feature;

use App\Models\Course;
use App\Models\Student;
use App\Services\CreditLedgerService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use LogicException;
use Tests\TestCase;

class CreditTransferTest extends TestCase
{
    use RefreshDatabase;

    public function test_transfer_creates_paired_immutable_entries_and_moves_balance_atomically(): void
    {
        $sender = Student::factory()->create();
        $receiver = Student::factory()->create();
        $course = Course::factory()->create();
        $ledger = app(CreditLedgerService::class);
        $ledger->grant($sender, $course, '12.50', 'gift', 'transfer-seed');

        $transfer = $ledger->transfer($sender, $receiver, $course, '4.25', 'family-transfer-001', 'Sibling course transfer');

        $this->assertSame('4.25', $transfer->quantity);
        $this->assertSame('transfer_out', $transfer->transfer_out->type);
        $this->assertSame('-4.25', $transfer->transfer_out->quantity);
        $this->assertSame('transfer_in', $transfer->transfer_in->type);
        $this->assertSame('4.25', $transfer->transfer_in->quantity);
        $this->assertSame('8.25', $ledger->balance($sender, $course));
        $this->assertSame('4.25', $ledger->balance($receiver, $course));
        $this->assertSame(1, DB::table('credit_transfers')->count());
        $this->assertSame(3, DB::table('credit_transactions')->count());
    }

    public function test_repeating_the_same_transfer_is_idempotent(): void
    {
        $sender = Student::factory()->create();
        $receiver = Student::factory()->create();
        $course = Course::factory()->create();
        $ledger = app(CreditLedgerService::class);
        $ledger->grant($sender, $course, '5', 'gift', 'transfer-idempotent-seed');

        $first = $ledger->transfer($sender, $receiver, $course, '2', 'transfer-idempotent-key');
        $second = $ledger->transfer($sender, $receiver, $course, '2.00', 'transfer-idempotent-key');

        $this->assertSame($first->id, $second->id);
        $this->assertSame('3.00', $ledger->balance($sender, $course));
        $this->assertSame('2.00', $ledger->balance($receiver, $course));
        $this->assertSame(3, DB::table('credit_transactions')->count());
    }

    public function test_insufficient_balance_rolls_back_transfer_register_and_both_entries(): void
    {
        $sender = Student::factory()->create();
        $receiver = Student::factory()->create();
        $course = Course::factory()->create();

        try {
            app(CreditLedgerService::class)->transfer($sender, $receiver, $course, '1', 'transfer-insufficient');
            $this->fail('Expected an insufficient balance exception.');
        } catch (LogicException $exception) {
            $this->assertSame('Insufficient credit balance.', $exception->getMessage());
        }

        $this->assertDatabaseCount('credit_transfers', 0);
        $this->assertDatabaseCount('credit_transactions', 0);
        $this->assertSame('0.00', app(CreditLedgerService::class)->balance($sender, $course));
        $this->assertSame('0.00', app(CreditLedgerService::class)->balance($receiver, $course));
    }

    public function test_transfer_rejects_same_student_and_non_positive_quantity(): void
    {
        $student = Student::factory()->create();
        $course = Course::factory()->create();
        $ledger = app(CreditLedgerService::class);

        try {
            $ledger->transfer($student, $student, $course, '1', 'transfer-self');
            $this->fail('Expected same-student transfer to be rejected.');
        } catch (InvalidArgumentException $exception) {
            $this->assertSame('Credits cannot be transferred to the same student.', $exception->getMessage());
        }

        $this->expectException(InvalidArgumentException::class);
        $ledger->transfer($student, Student::factory()->create(), $course, '0', 'transfer-zero');
    }

    public function test_transfer_reversal_is_paired_and_rejected_if_receiver_has_spent_the_credits(): void
    {
        $sender = Student::factory()->create();
        $receiver = Student::factory()->create();
        $course = Course::factory()->create();
        $ledger = app(CreditLedgerService::class);
        $ledger->grant($sender, $course, '5', 'gift', 'transfer-reversal-seed');
        $transfer = $ledger->transfer($sender, $receiver, $course, '3', 'transfer-reversal-pair');
        $ledger->consume($receiver, $course, '1', 'transfer-reversal-consume');

        try {
            $ledger->reverseTransfer((int) $transfer->id, 'transfer-reversal-blocked');
            $this->fail('Expected transfer reversal to be blocked after the recipient spent credits.');
        } catch (LogicException $exception) {
            $this->assertStringContainsString('negative', $exception->getMessage());
        }

        $this->assertSame('2.00', $ledger->balance($sender, $course));
        $this->assertSame('2.00', $ledger->balance($receiver, $course));
        $this->assertDatabaseCount('credit_transfers', 1);
        $this->assertDatabaseCount('credit_transactions', 3);
    }

    public function test_successful_transfer_reversal_reverses_both_sides_once(): void
    {
        $sender = Student::factory()->create();
        $receiver = Student::factory()->create();
        $course = Course::factory()->create();
        $ledger = app(CreditLedgerService::class);
        $ledger->grant($sender, $course, '5', 'gift', 'transfer-reversal-success-seed');
        $transfer = $ledger->transfer($sender, $receiver, $course, '3', 'transfer-reversal-success');

        $reversed = $ledger->reverseTransfer((int) $transfer->id, 'transfer-reversal-success-undo');
        $retry = $ledger->reverseTransfer((int) $transfer->id, 'transfer-reversal-success-undo');

        $this->assertSame($reversed->id, $retry->id);
        $this->assertSame('5.00', $ledger->balance($sender, $course));
        $this->assertSame('0.00', $ledger->balance($receiver, $course));
        $this->assertNotNull($reversed->transfer_out_reversal_transaction_id);
        $this->assertNotNull($reversed->transfer_in_reversal_transaction_id);
        $this->assertSame(5, DB::table('credit_transactions')->count());
    }

    public function test_transfer_idempotency_key_cannot_be_reused_for_another_receiver_or_amount(): void
    {
        $sender = Student::factory()->create();
        $receiver = Student::factory()->create();
        $otherReceiver = Student::factory()->create();
        $course = Course::factory()->create();
        $ledger = app(CreditLedgerService::class);
        $ledger->grant($sender, $course, '10', 'gift', 'transfer-key-seed');
        $ledger->transfer($sender, $receiver, $course, '2', 'transfer-key-reuse');

        $this->expectException(LogicException::class);
        $ledger->transfer($sender, $otherReceiver, $course, '2', 'transfer-key-reuse');
    }
}
