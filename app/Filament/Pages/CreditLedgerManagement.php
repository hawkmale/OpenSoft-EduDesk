<?php

namespace App\Filament\Pages;

use App\Models\Course;
use App\Models\CreditAccount;
use App\Models\CreditPackage;
use App\Models\Enrollment;
use App\Models\CreditTransaction;
use App\Models\Student;
use App\Services\CreditLedgerService;
use App\Services\CreditPackageSaleService;
use BackedEnum;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use LogicException;
use InvalidArgumentException;
use RuntimeException;

class CreditLedgerManagement extends Page
{
    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-wallet';

    protected static ?int $navigationSort = 230;

    protected string $view = 'filament.pages.credit-ledger-management';

    public ?int $studentId = null;

    public ?int $courseId = null;

    public ?int $transferToStudentId = null;

    public string $transferQuantity = '1.00';

    public ?string $transferNote = null;

    public string $transactionType = 'purchase';

    public string $quantity = '10.00';

    public string $adjustmentDirection = 'add';

    public ?int $packageId = null;

    public ?string $note = null;

    public ?string $reviewReason = null;

    public static function canAccess(): bool
    {
        return auth()->user()?->can('enrollments.edit') ?? false;
    }

    public static function getNavigationGroup(): ?string
    {
        return __('Administration');
    }

    public static function getNavigationLabel(): string
    {
        return __('Credit Ledger');
    }

    public function getTitle(): string|Htmlable
    {
        return __('Credit Ledger');
    }

    public function updatedStudentId(): void
    {
        $this->courseId = null;
        $this->resetValidation();
    }

    public function updatedTransactionType(): void
    {
        if ($this->transactionType !== 'purchase') {
            $this->packageId = null;
        }

        $this->resetValidation();
    }

    public function updatedPackageId(): void
    {
        if ($this->packageId) {
            $package = CreditPackage::query()->where('is_active', true)->find($this->packageId);
            if ($package) {
                $this->quantity = (string) $package->credits;
            }
        }

        $this->resetValidation();
    }

    public function transferCredits(CreditLedgerService $ledger): void
    {
        $this->validate([
            'studentId' => ['required', 'integer', Rule::exists('students', 'id')],
            'courseId' => ['required', 'integer', Rule::exists('courses', 'id')],
            'transferToStudentId' => ['required', 'integer', Rule::exists('students', 'id'), 'different:studentId'],
            'transferQuantity' => ['required', 'regex:/^\d{1,8}(?:\.\d{1,2})?$/'],
            'transferNote' => ['nullable', 'string', 'max:1000'],
        ]);

        $receiverEnrolled = Enrollment::query()
            ->where('student_id', $this->transferToStudentId)
            ->where('course_id', $this->courseId)
            ->exists();
        $receiverHasAccount = CreditAccount::query()
            ->where('student_id', $this->transferToStudentId)
            ->where('course_id', $this->courseId)
            ->exists();
        if (! $receiverEnrolled && ! $receiverHasAccount) {
            $this->addError('transferToStudentId', __('The receiving student must be enrolled in this course or already have a credit account.'));
            return;
        }

        try {
            $result = $ledger->transfer(
                Student::findOrFail($this->studentId),
                Student::findOrFail($this->transferToStudentId),
                Course::findOrFail($this->courseId),
                $this->transferQuantity,
                'manual-transfer:'.Str::uuid(),
                $this->transferNote,
            );
        } catch (LogicException|InvalidArgumentException $exception) {
            Notification::make()->title(__('Credit transfer was not recorded'))->body($exception->getMessage())->danger()->send();
            return;
        }

        $this->transferToStudentId = null;
        $this->transferQuantity = '1.00';
        $this->transferNote = null;

        Notification::make()
            ->title(__('Credits transferred'))
            ->body(__('Transfer :quantity completed. Both student ledgers were updated.', ['quantity' => $result->quantity]))
            ->success()->send();
    }

    public function createPackageInvoice(CreditPackageSaleService $sales): void
    {
        if (! auth()->user()?->can('invoices.edit')) {
            Notification::make()
                ->title(__('You do not have permission to issue invoices.'))
                ->danger()
                ->send();

            return;
        }

        $this->validate([
            'studentId' => ['required', 'integer', Rule::exists('students', 'id')],
            'courseId' => ['required', 'integer', Rule::exists('courses', 'id')],
            'packageId' => ['required', 'integer', Rule::exists('credit_packages', 'id')->where(fn ($query) => $query->where('is_active', true))],
            'note' => ['nullable', 'string', 'max:1000'],
        ]);

        try {
            $invoice = $sales->createInvoice(
                Student::findOrFail($this->studentId),
                Course::findOrFail($this->courseId),
                CreditPackage::query()->where('is_active', true)->findOrFail($this->packageId),
                $this->note,
            );
        } catch (InvalidArgumentException|LogicException|RuntimeException $exception) {
            Notification::make()
                ->title(__('Package invoice was not created'))
                ->body($exception->getMessage())
                ->danger()
                ->send();

            return;
        }

        $this->note = null;

        Notification::make()
            ->title(__('Package invoice created'))
            ->body(__('Invoice :reference is awaiting full payment. Credits will be added only after it is fully paid.', ['reference' => $invoice->invoice_reference]))
            ->success()
            ->send();
    }

    public function reversePackageSale(int $saleId, CreditLedgerService $ledger): void
    {
        $this->validate([
            'reviewReason' => ['required', 'string', 'min:5', 'max:1000'],
        ]);

        try {
            \Illuminate\Support\Facades\DB::transaction(function () use ($saleId, $ledger): void {
                $sale = \Illuminate\Support\Facades\DB::table('credit_package_sales')
                    ->where('id', $saleId)
                    ->where('student_id', $this->studentId)
                    ->where('course_id', $this->courseId)
                    ->where('status', 'review_required')
                    ->lockForUpdate()
                    ->first();

                if (! $sale || ! $sale->credit_transaction_id) {
                    throw new InvalidArgumentException('This package sale is not eligible for a credit reversal.');
                }

                $ledger->reverse(
                    (int) $sale->credit_transaction_id,
                    'package-sale-reversal:'.$sale->id,
                    $this->reviewReason,
                );

                \Illuminate\Support\Facades\DB::table('credit_package_sales')->where('id', $sale->id)->update([
                    'status' => 'reversed',
                    'review_note' => $this->reviewReason,
                    'updated_at' => now(),
                ]);
            }, 3);
        } catch (LogicException|InvalidArgumentException $exception) {
            Notification::make()
                ->title(__('Credit reversal was not recorded'))
                ->body($exception->getMessage())
                ->danger()
                ->send();

            return;
        }

        $this->reviewReason = null;

        Notification::make()
            ->title(__('Package credits reversed'))
            ->body(__('The reversal was added to the immutable credit ledger. Cash refunds must be recorded separately.'))
            ->success()
            ->send();
    }

    public function saveTransaction(CreditLedgerService $ledger): void
    {
        $this->validate([
            'studentId' => ['required', 'integer', Rule::exists('students', 'id')],
            'courseId' => ['required', 'integer', Rule::exists('courses', 'id')],
            'transactionType' => ['required', Rule::in(['purchase', 'gift', 'adjustment'])],
            'quantity' => ['required', 'regex:/^\d{1,8}(?:\.\d{1,2})?$/'],
            'adjustmentDirection' => ['required', Rule::in(['add', 'deduct'])],
            'packageId' => ['nullable', 'integer', Rule::exists('credit_packages', 'id')->where(fn ($query) => $query->where('is_active', true))],
            'note' => ['nullable', 'string', 'max:1000'],
        ]);

        if ($this->transactionType === 'adjustment' && blank($this->note)) {
            $this->addError('note', __('A reason is required for a manual adjustment.'));
            return;
        }

        if ($this->transactionType === 'purchase') {
            $this->addError('packageId', __('All package purchases must be invoiced. Select a package and create an invoice; use Gift credits for complimentary credits.'));
            return;
        }

        $student = Student::findOrFail($this->studentId);
        $course = Course::findOrFail($this->courseId);

        $hasEnrollment = Enrollment::query()
            ->where('student_id', $student->id)
            ->where('course_id', $course->id)
            ->exists();
        $hasExistingAccount = CreditAccount::query()
            ->where('student_id', $student->id)
            ->where('course_id', $course->id)
            ->exists();

        if (! $hasEnrollment && ! $hasExistingAccount) {
            $this->addError('courseId', __('The selected student is not enrolled in this course and has no credit account.'));
            return;
        }

        try {
            if ($this->transactionType === 'purchase' || $this->transactionType === 'gift') {
                $packageId = null;

                if ($this->transactionType === 'purchase' && $this->packageId) {
                    $package = CreditPackage::query()->where('is_active', true)->findOrFail($this->packageId);
                    $this->quantity = (string) $package->credits;
                    $packageId = $package->id;
                }

                $ledger->grant(
                    $student,
                    $course,
                    $this->quantity,
                    $this->transactionType,
                    'manual:'.Str::uuid(),
                    $this->note,
                    $packageId,
                );
            } else {
                $amount = $this->adjustmentDirection === 'deduct' ? '-'.$this->quantity : $this->quantity;
                $ledger->adjust(
                    $student,
                    $course,
                    $amount,
                    'manual:'.Str::uuid(),
                    (string) $this->note,
                );
            }
        } catch (LogicException|InvalidArgumentException $exception) {
            Notification::make()
                ->title(__('Credit transaction was not recorded'))
                ->body($exception->getMessage())
                ->danger()
                ->send();

            return;
        }

        $this->quantity = '10.00';
        $this->note = null;
        $this->packageId = null;
        $this->resetValidation();

        Notification::make()
            ->title(__('Credit transaction recorded'))
            ->success()
            ->send();
    }

    protected function getViewData(): array
    {
        $students = Student::query()
            ->with('user')
            ->orderBy('id')
            ->get();

        $courses = Course::query()
            ->when($this->studentId, function ($query): void {
                $query->where(function ($courses): void {
                    $courses->whereHas('enrollments', fn ($enrollments) => $enrollments->where('student_id', $this->studentId))
                        ->orWhereIn('id', \Illuminate\Support\Facades\DB::table('credit_accounts')->select('course_id')->where('student_id', $this->studentId));
                });
            })
            ->orderBy('name')
            ->get();

        $account = null;
        $transactions = collect();
        $packageSales = collect();

        if ($this->studentId && $this->courseId) {
            $account = CreditAccount::query()
                ->where('student_id', $this->studentId)
                ->where('course_id', $this->courseId)
                ->first();

            if ($account) {
                $transactions = CreditTransaction::query()
                    ->where('credit_account_id', $account->id)
                    ->with('package')
                    ->latest('id')
                    ->limit(50)
                    ->get();
            }

            $packageSales = \Illuminate\Support\Facades\DB::table('credit_package_sales as sales')
                ->join('invoices', 'invoices.id', '=', 'sales.invoice_id')
                ->where('sales.student_id', $this->studentId)
                ->where('sales.course_id', $this->courseId)
                ->orderByDesc('sales.id')
                ->limit(20)
                ->get([
                    'sales.id',
                    'sales.package_name_snapshot',
                    'sales.credits_snapshot',
                    'sales.status',
                    'sales.review_note',
                    'invoices.reference as invoice_reference',
                    'invoices.status as invoice_status',
                ]);
        }

        return [
            'students' => $students,
            'courses' => $courses,
            'account' => $account,
            'transactions' => $transactions,
            'packages' => CreditPackage::query()->where('is_active', true)->orderBy('name')->get(),
            'packageSales' => $packageSales,
        ];
    }
}
