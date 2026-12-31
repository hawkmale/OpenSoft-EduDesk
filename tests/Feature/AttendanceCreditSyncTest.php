<?php

namespace Tests\Feature;

use App\Models\Attendance;
use App\Models\Course;
use App\Models\Event;
use App\Models\Student;
use App\Services\CreditLedgerService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AttendanceCreditSyncTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        foreach ([1, 2, 3, 4] as $id) {
            \DB::table('attendance_types')->insertOrIgnore([
                'id' => $id,
                'name' => json_encode(['en' => 'Type '.$id]),
            ]);
        }
    }

    private function attendanceFixture(): array
    {
        $student = Student::factory()->create();
        $course = Course::factory()->create();
        $event = Event::factory()->create([
            'course_id' => $course->id,
            'start' => now()->addDay(),
            'end' => now()->addDay()->addHour(),
        ]);

        return [$student, $course, $event];
    }

    public function test_present_attendance_consumes_exactly_one_credit_once(): void
    {
        [$student, $course, $event] = $this->attendanceFixture();
        $ledger = app(CreditLedgerService::class);
        $ledger->grant($student, $course, '5', 'purchase', 'attendance-test-package');

        $attendance = Attendance::create([
            'student_id' => $student->id,
            'event_id' => $event->id,
            'attendance_type_id' => 1,
        ]);

        $this->assertSame('4.00', $ledger->balance($student, $course));

        // Saving the same Present state repeatedly must not create another deduction.
        $attendance->save();
        $attendance->save();

        $this->assertSame('4.00', $ledger->balance($student, $course));
        $this->assertSame(2, \DB::table('credit_transactions')->count());
    }

    public function test_changing_present_to_late_reverses_the_deduction_and_back_again_consumes_once(): void
    {
        [$student, $course, $event] = $this->attendanceFixture();
        $ledger = app(CreditLedgerService::class);
        $ledger->grant($student, $course, '5', 'purchase', 'attendance-transition-package');

        $attendance = Attendance::create([
            'student_id' => $student->id,
            'event_id' => $event->id,
            'attendance_type_id' => 1,
        ]);
        $this->assertSame('4.00', $ledger->balance($student, $course));

        $attendance->update(['attendance_type_id' => 2]);
        $this->assertSame('5.00', $ledger->balance($student, $course));

        $attendance->update(['attendance_type_id' => 1]);
        $this->assertSame('4.00', $ledger->balance($student, $course));

        $attendance->save();
        $this->assertSame('4.00', $ledger->balance($student, $course));
        $this->assertSame(4, \DB::table('credit_transactions')->count());
    }

    public function test_present_attendance_is_saved_as_an_exception_when_balance_is_empty_and_retried_after_top_up(): void
    {
        [$student, $course, $event] = $this->attendanceFixture();
        $ledger = app(CreditLedgerService::class);

        $attendance = Attendance::create([
            'student_id' => $student->id,
            'event_id' => $event->id,
            'attendance_type_id' => 1,
        ]);

        $this->assertSame('0.00', $ledger->balance($student, $course));
        $this->assertDatabaseHas('credit_exceptions', [
            'attendance_id' => $attendance->id,
            'status' => 'open',
            'reason' => 'Insufficient credit balance',
        ]);

        $ledger->grant($student, $course, '2', 'purchase', 'top-up-after-attendance');
        $attendance->save();

        $this->assertSame('1.00', $ledger->balance($student, $course));
        $this->assertDatabaseHas('credit_exceptions', [
            'attendance_id' => $attendance->id,
            'status' => 'resolved',
        ]);
    }

    public function test_late_excused_absence_and_unexcused_absence_do_not_consume_credits(): void
    {
        foreach ([2, 3, 4] as $typeId) {
            [$student, $course, $event] = $this->attendanceFixture();
            $ledger = app(CreditLedgerService::class);
            $ledger->grant($student, $course, '3', 'purchase', 'non-present-package-'.$typeId);

            Attendance::create([
                'student_id' => $student->id,
                'event_id' => $event->id,
                'attendance_type_id' => $typeId,
            ]);

            $this->assertSame('3.00', $ledger->balance($student, $course));
            $this->assertDatabaseCount('attendance_credit_states', 0);
            $this->assertSame(1, \DB::table('credit_transactions')
                ->where('credit_account_id', \DB::table('credit_accounts')
                    ->where('student_id', $student->id)
                    ->where('course_id', $course->id)
                    ->value('id'))
                ->count());
        }
    }
}
