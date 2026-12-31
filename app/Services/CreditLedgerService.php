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
     * Add credits to a student's account. Supported types are purchase, gift,
     * transfer_in, refund and adjustment.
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
        if (! in_array($type, ['purchase', 'gift', 'transfer_in', 'refund', 'adjustment'], true)) {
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

        if (($type === 'consume' && $quantityMinor >= 0) || (! in_array($type, ['consume', 'adjustment'], true) && $quantityMinor <= 0)) {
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
