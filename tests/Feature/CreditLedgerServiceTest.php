<?php

namespace Tests\Feature;

use App\Models\Course;
use App\Models\CreditAccount;
use App\Models\CreditTransaction;
use App\Models\Student;
use App\Services\CreditLedgerService;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Foundation\Testing\RefreshDatabase;
use InvalidArgumentException;
use LogicException;
use Tests\TestCase;

class CreditLedgerServiceTest extends TestCase
{
    use RefreshDatabase;

    private function studentAndCourse(): array
    {
        return [Student::factory()->create(), Course::factory()->create()];
    }

    public function test_grant_and_consume_update_the_account_and_append_ledger_rows(): void
    {
        [$student, $course] = $this->studentAndCourse();
        $ledger = app(CreditLedgerService::class);

        $grant = $ledger->grant($student, $course, '10.50', 'purchase', 'purchase-001');
        $consume = $ledger->consume($student, $course, '2.25', 'attendance-001');

        $this->assertSame('10.50', $grant->balance_after);
        $this->assertSame('-2.25', $consume->quantity);
        $this->assertSame('8.25', $ledger->balance($student, $course));
        $this->assertDatabaseCount('credit_transactions', 2);
    }

    public function test_retry_with_same_idempotency_key_does_not_double_grant(): void
    {
        [$student, $course] = $this->studentAndCourse();
        $ledger = app(CreditLedgerService::class);

        $first = $ledger->grant($student, $course, '5', 'gift', 'gift-001');
        $retry = $ledger->grant($student, $course, '5.00', 'gift', 'gift-001');

        $this->assertSame($first->id, $retry->id);
        $this->assertSame('5.00', $ledger->balance($student, $course));
        $this->assertDatabaseCount('credit_transactions', 1);
    }

    public function test_idempotency_key_cannot_be_reused_for_a_different_request(): void
    {
        [$student, $course] = $this->studentAndCourse();
        $ledger = app(CreditLedgerService::class);

        $ledger->grant($student, $course, '5', 'gift', 'same-key');

        $this->expectException(LogicException::class);
        $ledger->grant($student, $course, '6', 'gift', 'same-key');
    }

    public function test_insufficient_balance_rolls_back_without_creating_a_transaction(): void
    {
        [$student, $course] = $this->studentAndCourse();
        $ledger = app(CreditLedgerService::class);

        try {
            $ledger->consume($student, $course, '1', 'consume-empty');
            $this->fail('Expected insufficient balance exception.');
        } catch (LogicException $exception) {
            $this->assertSame('Insufficient credit balance.', $exception->getMessage());
        }

        $this->assertSame('0.00', $ledger->balance($student, $course));
        $this->assertDatabaseCount('credit_transactions', 0);
    }

    public function test_reversal_adds_a_new_opposite_entry_and_cannot_be_repeated(): void
    {
        [$student, $course] = $this->studentAndCourse();
        $ledger = app(CreditLedgerService::class);

        $original = $ledger->grant($student, $course, '4', 'gift', 'gift-reversible');
        $reversal = $ledger->reverse($original->id, 'gift-reversal');

        $this->assertSame('-4.00', $reversal->quantity);
        $this->assertSame('0.00', $ledger->balance($student, $course));
        $this->assertDatabaseCount('credit_transactions', 2);

        $this->expectException(QueryException::class);
        $ledger->reverse($original->id, 'gift-reversal-second');
    }

    public function test_reversal_is_rejected_if_it_would_make_the_balance_negative(): void
    {
        [$student, $course] = $this->studentAndCourse();
        $ledger = app(CreditLedgerService::class);

        $grant = $ledger->grant($student, $course, '5', 'purchase', 'purchase-to-reverse');
        $ledger->consume($student, $course, '3', 'consume-before-reverse');

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('Reverse dependent transactions first.');
        $ledger->reverse($grant->id, 'reverse-purchase');
    }

    public function test_consumption_rejects_negative_input_and_more_than_two_decimal_places(): void
    {
        [$student, $course] = $this->studentAndCourse();
        $ledger = app(CreditLedgerService::class);

        try {
            $ledger->consume($student, $course, '-1', 'negative-consume');
            $this->fail('Expected negative consumption to be rejected.');
        } catch (InvalidArgumentException $exception) {
            $this->assertSame('Consumed quantity must be greater than zero.', $exception->getMessage());
        }

        $this->expectException(InvalidArgumentException::class);
        $ledger->grant($student, $course, '1.005', 'gift', 'too-precise');
    }

    public function test_signed_manual_adjustments_are_recorded_and_cannot_overdraw(): void
    {
        [$student, $course] = $this->studentAndCourse();
        $ledger = app(CreditLedgerService::class);

        $ledger->grant($student, $course, '5', 'purchase', 'adjustment-start');
        $debit = $ledger->adjust($student, $course, '-1.50', 'manual-adjust-debit', 'Correct duplicate credit');
        $credit = $ledger->adjust($student, $course, '0.25', 'manual-adjust-credit', 'Small goodwill correction');

        $this->assertSame('-1.50', $debit->quantity);
        $this->assertSame('3.50', $debit->balance_after);
        $this->assertSame('0.25', $credit->quantity);
        $this->assertSame('3.75', $ledger->balance($student, $course));

        $this->expectException(LogicException::class);
        $ledger->adjust($student, $course, '-4', 'manual-adjust-overdraw', 'Invalid debit');
    }

    public function test_manual_adjustment_requires_a_reason(): void
    {
        [$student, $course] = $this->studentAndCourse();

        $this->expectException(InvalidArgumentException::class);
        app(CreditLedgerService::class)->adjust($student, $course, '1', 'adjust-no-reason', ' ');
    }

    public function test_credit_account_balance_cannot_be_changed_directly(): void
    {
        [$student, $course] = $this->studentAndCourse();
        $ledger = app(CreditLedgerService::class);
        $ledger->grant($student, $course, '2', 'gift', 'protected-balance');

        $account = CreditAccount::where('student_id', $student->id)
            ->where('course_id', $course->id)
            ->firstOrFail();

        $this->expectException(LogicException::class);
        $account->balance = '999.00';
        $account->save();
    }

    public function test_credit_transactions_cannot_be_updated(): void
    {
        [$student, $course] = $this->studentAndCourse();
        $transaction = app(CreditLedgerService::class)->grant($student, $course, '2', 'gift', 'immutable-update');

        $record = CreditTransaction::findOrFail($transaction->id);

        $this->expectException(LogicException::class);
        $record->note = 'attempted edit';
        $record->save();
    }

    public function test_credit_transactions_cannot_be_deleted(): void
    {
        [$student, $course] = $this->studentAndCourse();
        $transaction = app(CreditLedgerService::class)->grant($student, $course, '2', 'gift', 'immutable-delete');

        $record = CreditTransaction::findOrFail($transaction->id);

        $this->expectException(LogicException::class);
        $record->delete();
    }

    public function test_package_purchase_snapshots_name_price_and_currency_in_the_ledger(): void
    {
        [$student, $course] = $this->studentAndCourse();
        $packageId = DB::table('credit_packages')->insertGetId([
            'name' => '20 Lesson Pack',
            'credits' => '20.00',
            'price_minor' => 320000,
            'validity_days' => 180,
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $transaction = app(CreditLedgerService::class)->grant(
            $student, $course, '20', 'purchase', 'package-purchase-001',
            'Front desk sale', $packageId,
        );

        $this->assertSame('20 Lesson Pack', $transaction->package_name_snapshot);
        $this->assertSame(320000, (int) $transaction->package_price_minor);
        $this->assertSame(config('academico.currency_code', 'USD'), $transaction->package_currency_code);

        DB::table('credit_packages')->where('id', $packageId)->update([
            'name' => 'Renamed package',
            'price_minor' => 400000,
        ]);

        $stored = DB::table('credit_transactions')->where('id', $transaction->id)->first();
        $this->assertSame('20 Lesson Pack', $stored->package_name_snapshot);
        $this->assertSame(320000, (int) $stored->package_price_minor);

        $reversal = app(CreditLedgerService::class)->reverse($transaction->id, 'package-reversal-001');
        $this->assertSame('20 Lesson Pack', $reversal->package_name_snapshot);
        $this->assertSame(320000, (int) $reversal->package_price_minor);
    }

    public function test_inactive_package_cannot_be_used_for_a_purchase(): void
    {
        [$student, $course] = $this->studentAndCourse();
        $packageId = DB::table('credit_packages')->insertGetId([
            'name' => 'Inactive Pack',
            'credits' => '10.00',
            'price_minor' => 100000,
            'validity_days' => null,
            'is_active' => false,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->expectException(InvalidArgumentException::class);
        app(CreditLedgerService::class)->grant($student, $course, '10', 'purchase', 'inactive-package', null, $packageId);
    }

    public function test_package_quantity_must_match_package_definition(): void
    {
        [$student, $course] = $this->studentAndCourse();
        $packageId = DB::table('credit_packages')->insertGetId([
            'name' => 'Ten Lesson Pack',
            'credits' => '10.00',
            'price_minor' => 100000,
            'validity_days' => null,
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->expectException(InvalidArgumentException::class);
        app(CreditLedgerService::class)->grant($student, $course, '9', 'purchase', 'wrong-package-quantity', null, $packageId);
    }

    public function test_zero_quantity_is_rejected(): void
    {
        [$student, $course] = $this->studentAndCourse();

        $this->expectException(InvalidArgumentException::class);
        app(CreditLedgerService::class)->grant($student, $course, '0', 'gift', 'zero-gift');
    }
}
