<?php

namespace App\Services;

use App\Models\Attendance;
use App\Models\Course;
use App\Models\Student;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use LogicException;
use RuntimeException;
use stdClass;

class CreditLedgerService
{
    private const SCALE = 100;

    /**
     * Add credits to a student's account. Transfer-in entries are only created
     * through transfer(), so the paired sender debit cannot be bypassed.
     */
    public function grant(
        Student $student,
        Course $course,
        string|int|float $quantity,
        string $type,
        string $idempotencyKey,
        ?string $note = null,
        ?int $packageId = null,
        ?string $sourceType = null,
        ?int $sourceId = null,
        ?array $packageSnapshot = null,
    ): stdClass {
        if (! in_array($type, ['purchase', 'gift', 'refund', 'adjustment'], true)) {
            throw new InvalidArgumentException('Unsupported credit grant type.');
        }

        if ($packageId !== null && $type !== 'purchase') {
            throw new InvalidArgumentException('A package can only be attached to a purchase transaction.');
        }

        return $this->post(
            $student,
            $course,
            $quantity,
            $type,
            $idempotencyKey,
            $note,
            $packageId,
            $sourceType,
            $sourceId,
            $packageSnapshot,
        );
    }

    /** Consume credits, refusing to create a negative balance. */
    public function consume(
        Student $student,
        Course $course,
        string|int|float $quantity,
        string $idempotencyKey,
        ?string $note = null,
        ?string $sourceType = null,
        ?int $sourceId = null,
    ): stdClass {
        $amount = $this->decimal($quantity);

        if (str_starts_with($amount, '-') || $this->toMinorUnits($amount) <= 0) {
            throw new InvalidArgumentException('Consumed quantity must be greater than zero.');
        }

        return $this->post(
            $student,
            $course,
            '-'.$amount,
            'consume',
            $idempotencyKey,
            $note,
            null,
            $sourceType,
            $sourceId,
        );
    }

    /**
     * Record a signed manual balance adjustment with an auditable reason.
     */
    public function adjust(
        Student $student,
        Course $course,
        string|int|float $quantity,
        string $idempotencyKey,
        string $reason,
    ): stdClass {
        $amount = $this->decimal($quantity);

        if ($this->toMinorUnits($amount) === 0 || trim($reason) === '') {
            throw new InvalidArgumentException('A non-zero adjustment and a reason are required.');
        }

        return $this->post(
            $student,
            $course,
            $amount,
            'adjustment',
            $idempotencyKey,
            $reason,
            null,
            'manual_adjustment',
            null,
        );
    }

    /**
     * Transfer credits between two students for the same course.
     * Both ledger entries and the transfer register are committed atomically.
     */
    public function transfer(
        Student $fromStudent,
        Student $toStudent,
        Course $course,
        string|int|float $quantity,
        string $idempotencyKey,
        ?string $note = null,
    ): stdClass {
        if ((int) $fromStudent->id === (int) $toStudent->id) {
            throw new InvalidArgumentException('Credits cannot be transferred to the same student.');
        }

        $amount = $this->decimal($quantity);
        if ($this->toMinorUnits($amount) <= 0) {
            throw new InvalidArgumentException('Transfer quantity must be greater than zero.');
        }
        if (trim($idempotencyKey) === '' || strlen($idempotencyKey) > 80) {
            throw new InvalidArgumentException('A transfer idempotency key of 1–80 characters is required.');
        }

        return DB::transaction(function () use ($fromStudent, $toStudent, $course, $amount, $idempotencyKey, $note): stdClass {
            $existing = DB::table('credit_transfers')->where('idempotency_key', $idempotencyKey)->lockForUpdate()->first();
            if ($existing) {
                $sameRequest = (int) $existing->from_student_id === (int) $fromStudent->id
                    && (int) $existing->to_student_id === (int) $toStudent->id
                    && (int) $existing->course_id === (int) $course->id
                    && $this->toMinorUnits((string) $existing->quantity) === $this->toMinorUnits($amount);
                if (! $sameRequest) {
                    throw new LogicException('The transfer idempotency key was already used for a different request.');
                }

                return $this->transferResult((int) $existing->id);
            }

            $now = now();
            foreach ([$fromStudent, $toStudent] as $student) {
                DB::table('credit_accounts')->insertOrIgnore([
                    'student_id' => $student->id,
                    'course_id' => $course->id,
                    'balance' => '0.00',
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
            }

            $fromAccountId = (int) DB::table('credit_accounts')
                ->where('student_id', $fromStudent->id)->where('course_id', $course->id)->value('id');
            $toAccountId = (int) DB::table('credit_accounts')
                ->where('student_id', $toStudent->id)->where('course_id', $course->id)->value('id');

            $transferId = DB::table('credit_transfers')->insertGetId([
                'from_student_id' => $fromStudent->id,
                'to_student_id' => $toStudent->id,
                'course_id' => $course->id,
                'from_credit_account_id' => $fromAccountId,
                'to_credit_account_id' => $toAccountId,
                'quantity' => $amount,
                'idempotency_key' => $idempotencyKey,
                'transfer_out_transaction_id' => null,
                'transfer_in_transaction_id' => null,
                'operator_id' => auth()->id(),
                'note' => $note,
                'created_at' => $now,
                'updated_at' => $now,
            ]);

            $out = $this->post(
                $fromStudent, $course, '-'.$amount, 'transfer_out', $idempotencyKey.':out',
                $note, null, 'credit_transfer', (int) $transferId,
            );
            $in = $this->post(
                $toStudent, $course, $amount, 'transfer_in', $idempotencyKey.':in',
                $note, null, 'credit_transfer', (int) $transferId,
            );

            DB::table('credit_transfers')->where('id', $transferId)->update([
                'transfer_out_transaction_id' => $out->id,
                'transfer_in_transaction_id' => $in->id,
                'updated_at' => now(),
            ]);

            return $this->transferResult((int) $transferId);
        }, 3);
    }

    /** Reverse both sides of a transfer together. The receiver must still hold the transferred credits. */
    public function reverseTransfer(int $transferId, string $idempotencyKey, string $reason): stdClass
    {
        if (trim($idempotencyKey) === '' || strlen($idempotencyKey) > 80 || trim($reason) === '') {
            throw new InvalidArgumentException('A transfer reversal key and reason are required.');
        }

        return DB::transaction(function () use ($transferId, $idempotencyKey, $reason): stdClass {
            $transfer = DB::table('credit_transfers')->where('id', $transferId)->lockForUpdate()->first();
            if (! $transfer) {
                throw new InvalidArgumentException('Credit transfer not found.');
            }
            if ($transfer->reversed_at !== null) {
                if ($transfer->reversal_idempotency_key !== $idempotencyKey) {
                    throw new LogicException('This transfer has already been reversed with a different request key.');
                }
                return $this->transferResult($transferId);
            }

            // Reverse the receiver's incoming credits first. If they have already been spent,
            // this fails before the sender's balance is changed; the transaction rolls back.
            $incomingReversal = $this->reverse(
                (int) $transfer->transfer_in_transaction_id,
                $idempotencyKey.':undo-in',
                $reason,
            );
            $outgoingReversal = $this->reverse(
                (int) $transfer->transfer_out_transaction_id,
                $idempotencyKey.':undo-out',
                $reason,
            );

            DB::table('credit_transfers')->where('id', $transferId)->update([
                'transfer_in_reversal_transaction_id' => $incomingReversal->id,
                'transfer_out_reversal_transaction_id' => $outgoingReversal->id,
                'reversal_idempotency_key' => $idempotencyKey,
                'reversed_at' => now(),
                'updated_at' => now(),
            ]);

            return $this->transferResult($transferId);
        }, 3);
    }

    private function transferResult(int $transferId): stdClass
    {
        $transfer = DB::table('credit_transfers')->where('id', $transferId)->first();
        if (! $transfer || ! $transfer->transfer_out_transaction_id || ! $transfer->transfer_in_transaction_id) {
            throw new LogicException('The credit transfer is incomplete; no partial transfer is allowed.');
        }

        $transfer->transfer_out = DB::table('credit_transactions')->where('id', $transfer->transfer_out_transaction_id)->first();
        $transfer->transfer_in = DB::table('credit_transactions')->where('id', $transfer->transfer_in_transaction_id)->first();
        $transfer->transfer_out_reversal = $transfer->transfer_out_reversal_transaction_id
            ? DB::table('credit_transactions')->where('id', $transfer->transfer_out_reversal_transaction_id)->first()
            : null;
        $transfer->transfer_in_reversal = $transfer->transfer_in_reversal_transaction_id
            ? DB::table('credit_transactions')->where('id', $transfer->transfer_in_reversal_transaction_id)->first()
            : null;

        return $transfer;
    }

    /**
     * Reverse an original transaction with an opposite ledger entry.
     * The original row is never edited or deleted.
     */
    public function reverse(
        int $transactionId,
        string $idempotencyKey,
        ?string $note = null,
    ): stdClass {
        return DB::transaction(function () use ($transactionId, $idempotencyKey, $note): stdClass {
            $original = DB::table('credit_transactions')->where('id', $transactionId)->first();

            if (! $original) {
                throw new InvalidArgumentException('Credit transaction not found.');
            }

            if (in_array($original->type, ['transfer_out', 'transfer_in'], true)) {
                throw new LogicException('Transfer entries must be reversed as a paired transfer operation.');
            }

            if ($original->reversal_of_id !== null) {
                throw new InvalidArgumentException('A reversal transaction cannot itself be reversed.');
            }

            $account = DB::table('credit_accounts')
                ->where('id', $original->credit_account_id)
                ->lockForUpdate()
                ->first();

            if (! $account) {
                throw new RuntimeException('Credit account not found.');
            }

            $existing = DB::table('credit_transactions')
                ->where('idempotency_key', $idempotencyKey)
                ->first();

            if ($existing) {
                if ((int) $existing->reversal_of_id !== $transactionId) {
                    throw new LogicException('The idempotency key is already used by another transaction.');
                }

                return $existing;
            }

            $quantityMinor = -$this->toMinorUnits((string) $original->quantity);
            $newBalanceMinor = $this->toMinorUnits((string) $account->balance) + $quantityMinor;

            if ($newBalanceMinor < 0) {
                throw new LogicException('This reversal would make the credit balance negative. Reverse dependent transactions first.');
            }

            $now = now();
            DB::table('credit_accounts')->where('id', $account->id)->update([
                'balance' => $this->fromMinorUnits($newBalanceMinor),
                'updated_at' => $now,
            ]);

            $id = DB::table('credit_transactions')->insertGetId([
                'credit_account_id' => $account->id,
                'credit_package_id' => $original->credit_package_id,
                'package_name_snapshot' => $original->package_name_snapshot,
                'package_price_minor' => $original->package_price_minor,
                'package_currency_code' => $original->package_currency_code,
                'type' => 'reversal',
                'quantity' => $this->fromMinorUnits($quantityMinor),
                'balance_after' => $this->fromMinorUnits($newBalanceMinor),
                'source_type' => $original->source_type,
                'source_id' => $original->source_id,
                'idempotency_key' => $idempotencyKey,
                'reversal_of_id' => $transactionId,
                'operator_id' => auth()->id(),
                'note' => $note,
                'created_at' => $now,
                'updated_at' => $now,
            ]);

            return DB::table('credit_transactions')->where('id', $id)->first();
        }, 3);
    }

    /**
     * Synchronize the credit effect of an attendance record.
     * Only attendance type 1 (Present) consumes one credit. Late and both
     * absence types do not consume credits in the current EduDesk policy.
     */
    public function syncAttendance(Attendance $attendance): void
    {
        $attendance->loadMissing(['event', 'student']);
        $course = $attendance->event?->course;

        if (! $course || ! $attendance->student) {
            return;
        }

        // Do not create financial-history locks for ordinary non-present records.
        // Existing state rows are retained when a previously charged attendance is corrected.
        if ((int) $attendance->attendance_type_id !== 1
            && ! DB::table('attendance_credit_states')->where('attendance_id', $attendance->id)->exists()) {
            return;
        }

        DB::transaction(function () use ($attendance, $course): void {
            $now = now();

            // The unique attendance_id row serializes repeated saves of the same attendance.
            DB::table('attendance_credit_states')->insertOrIgnore([
                'attendance_id' => $attendance->id,
                'active_transaction_id' => null,
                'created_at' => $now,
                'updated_at' => $now,
            ]);

            $state = DB::table('attendance_credit_states')
                ->where('attendance_id', $attendance->id)
                ->lockForUpdate()
                ->first();

            if (! $state) {
                throw new RuntimeException('Unable to create or load attendance credit state.');
            }

            if ((int) $attendance->attendance_type_id === 1) {
                if ($state->active_transaction_id === null) {
                    DB::table('credit_accounts')->insertOrIgnore([
                        'student_id' => $attendance->student->id,
                        'course_id' => $course->id,
                        'balance' => '0.00',
                        'created_at' => $now,
                        'updated_at' => $now,
                    ]);

                    $accountId = DB::table('credit_accounts')
                        ->where('student_id', $attendance->student->id)
                        ->where('course_id', $course->id)
                        ->value('id');

                    try {
                        $transaction = $this->consume(
                            $attendance->student,
                            $course,
                            '1.00',
                            'attendance:'.$attendance->id.':consume:'.(string) \Illuminate\Support\Str::uuid(),
                            'Automatic deduction: present attendance',
                            'attendance',
                            (int) $attendance->id,
                        );
                    } catch (LogicException $exception) {
                        if ($exception->getMessage() !== 'Insufficient credit balance.') {
                            throw $exception;
                        }

                        DB::table('credit_exceptions')->updateOrInsert(
                            ['attendance_id' => $attendance->id],
                            [
                                'credit_account_id' => $accountId,
                                'requested_quantity' => '1.00',
                                'reason' => 'Insufficient credit balance',
                                'status' => 'open',
                                'resolved_at' => null,
                                'created_at' => $now,
                                'updated_at' => $now,
                            ],
                        );

                        return;
                    }

                    DB::table('attendance_credit_states')
                        ->where('id', $state->id)
                        ->update([
                            'active_transaction_id' => $transaction->id,
                            'updated_at' => now(),
                        ]);

                    DB::table('credit_exceptions')
                        ->where('attendance_id', $attendance->id)
                        ->where('status', 'open')
                        ->update([
                            'status' => 'resolved',
                            'resolved_at' => now(),
                            'updated_at' => now(),
                        ]);
                }

                return;
            }

            if ($state->active_transaction_id !== null) {
                $this->reverse(
                    (int) $state->active_transaction_id,
                    'attendance:'.$attendance->id.':reverse:'.$state->active_transaction_id,
                    'Automatic reversal: attendance is no longer present',
                );

                DB::table('attendance_credit_states')
                    ->where('id', $state->id)
                    ->update([
                        'active_transaction_id' => null,
                        'updated_at' => now(),
                    ]);
            }

            DB::table('credit_exceptions')
                ->where('attendance_id', $attendance->id)
                ->where('status', 'open')
                ->update([
                    'status' => 'cancelled',
                    'resolved_at' => now(),
                    'updated_at' => now(),
                ]);
        }, 3);
    }

    public function balance(Student $student, Course $course): string
    {
        $balance = DB::table('credit_accounts')
            ->where('student_id', $student->id)
            ->where('course_id', $course->id)
            ->value('balance');

        return $balance === null ? '0.00' : $this->decimal((string) $balance);
    }

    private function post(
        Student $student,
        Course $course,
        string|int|float $quantity,
        string $type,
        string $idempotencyKey,
        ?string $note,
        ?int $packageId,
        ?string $sourceType,
        ?int $sourceId,
        ?array $packageSnapshot = null,
    ): stdClass {
        $quantityMinor = $this->toMinorUnits($this->decimal($quantity));

        if ($quantityMinor === 0 || strlen($idempotencyKey) > 100 || trim($idempotencyKey) === '') {
            throw new InvalidArgumentException('A non-zero quantity and an idempotency key of 1–100 characters are required.');
        }

        if ((in_array($type, ['consume', 'transfer_out'], true) && $quantityMinor >= 0)
            || (! in_array($type, ['consume', 'transfer_out', 'adjustment'], true) && $quantityMinor <= 0)) {
            throw new InvalidArgumentException('The quantity sign does not match the transaction type.');
        }

        return DB::transaction(function () use (
            $student, $course, $quantityMinor, $type, $idempotencyKey, $note, $packageId, $sourceType, $sourceId, $packageSnapshot
        ): stdClass {
            $now = now();

            // insertOrIgnore plus the unique student/course key makes account creation safe
            // when two first-time transactions arrive at nearly the same time.
            DB::table('credit_accounts')->insertOrIgnore([
                'student_id' => $student->id,
                'course_id' => $course->id,
                'balance' => '0.00',
                'created_at' => $now,
                'updated_at' => $now,
            ]);

            $account = DB::table('credit_accounts')
                ->where('student_id', $student->id)
                ->where('course_id', $course->id)
                ->lockForUpdate()
                ->first();

            if (! $account) {
                throw new RuntimeException('Unable to create or load the credit account.');
            }

            $existing = DB::table('credit_transactions')
                ->where('idempotency_key', $idempotencyKey)
                ->first();

            if ($existing) {
                $sameRequest = (int) $existing->credit_account_id === (int) $account->id
                    && $this->toMinorUnits((string) $existing->quantity) === $quantityMinor
                    && $existing->type === $type
                    && (int) ($existing->credit_package_id ?? 0) === (int) ($packageId ?? 0);

                if (! $sameRequest) {
                    throw new LogicException('The idempotency key was already used for a different transaction.');
                }

                return $existing;
            }

            $package = null;
            if ($packageId !== null) {
                $package = DB::table('credit_packages')
                    ->where('id', $packageId)
                    ->lockForUpdate()
                    ->first();

                if (! $package || (! $package->is_active && $sourceType !== 'invoice_package_sale')) {
                    throw new InvalidArgumentException('The selected credit package is not available.');
                }

                if ($sourceType !== 'invoice_package_sale' && $this->toMinorUnits((string) $package->credits) !== $quantityMinor) {
                    throw new InvalidArgumentException('The purchase quantity must match the selected package credits.');
                }
            }

            $newBalanceMinor = $this->toMinorUnits((string) $account->balance) + $quantityMinor;

            if ($newBalanceMinor < 0) {
                throw new LogicException('Insufficient credit balance.');
            }

            $balance = $this->fromMinorUnits($newBalanceMinor);

            DB::table('credit_accounts')->where('id', $account->id)->update([
                'balance' => $balance,
                'updated_at' => $now,
            ]);

            $id = DB::table('credit_transactions')->insertGetId([
                'credit_account_id' => $account->id,
                'credit_package_id' => $packageId,
                'package_name_snapshot' => $packageSnapshot['name'] ?? $package?->name,
                'package_price_minor' => $packageSnapshot['price_minor'] ?? $package?->price_minor,
                'package_currency_code' => $packageSnapshot['currency_code'] ?? ($package ? config('academico.currency_code', 'USD') : null),
                'type' => $type,
                'quantity' => $this->fromMinorUnits($quantityMinor),
                'balance_after' => $balance,
                'source_type' => $sourceType,
                'source_id' => $sourceId,
                'idempotency_key' => $idempotencyKey,
                'reversal_of_id' => null,
                'operator_id' => auth()->id(),
                'note' => $note,
                'created_at' => $now,
                'updated_at' => $now,
            ]);

            return DB::table('credit_transactions')->where('id', $id)->first();
        }, 3);
    }

    private function decimal(string|int|float $value): string
    {
        $value = trim((string) $value);

        if (! preg_match('/^[+-]?\d+(?:\.\d{1,2})?$/', $value)) {
            throw new InvalidArgumentException('Credit quantity must be a decimal with at most two places.');
        }

        $negative = str_starts_with($value, '-');
        $unsigned = ltrim($value, '+-');
        [$whole, $fraction] = array_pad(explode('.', $unsigned, 2), 2, '');
        $whole = ltrim($whole, '0') ?: '0';

        if (strlen($whole) > 8) {
            throw new InvalidArgumentException('Credit quantity exceeds the supported range.');
        }

        $formatted = $whole.'.'.str_pad($fraction, 2, '0');

        return $negative && $formatted !== '0.00' ? '-'.$formatted : $formatted;
    }

    private function toMinorUnits(string $value): int
    {
        $negative = str_starts_with($value, '-');
        $unsigned = ltrim($value, '+-');
        [$whole, $fraction] = array_pad(explode('.', $unsigned, 2), 2, '0');
        $minor = ((int) $whole * self::SCALE) + (int) str_pad(substr($fraction, 0, 2), 2, '0');

        return $negative ? -$minor : $minor;
    }

    private function fromMinorUnits(int $value): string
    {
        return ($value < 0 ? '-' : '').intdiv(abs($value), self::SCALE).'.'.str_pad((string) (abs($value) % self::SCALE), 2, '0', STR_PAD_LEFT);
    }
}
