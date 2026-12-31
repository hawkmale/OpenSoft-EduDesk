<?php

namespace App\Filament\Pages;

use App\Models\Student;
use App\Services\StudentBusinessReportService;
use BackedEnum;
use Filament\Pages\Page;
use Illuminate\Contracts\Support\Htmlable;

class StudentBusinessAnalysis extends Page
{
    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-chart-bar';

    protected static ?int $navigationSort = 806;

    protected string $view = 'filament.pages.student-business-analysis';

    public ?int $studentId = null;

    /** @var array<string, mixed> */
    public array $reportData = [];

    public static function canAccess(): bool
    {
        return auth()->user()?->can('reports.view') ?? false;
    }

    public static function getNavigationGroup(): ?string
    {
        return __('Reports');
    }

    public static function getNavigationLabel(): string
    {
        return __('Student Business Analysis');
    }

    public function getTitle(): string|Htmlable
    {
        return __('Student Business Analysis');
    }

    public function updatedStudentId(): void
    {
        $this->loadReport();
    }

    public function loadReport(): void
    {
        $this->reportData = $this->studentId
            ? app(StudentBusinessReportService::class)->summarize($this->studentId)
            : [];
    }

    protected function getViewData(): array
    {
        return [
            'students' => Student::query()->with('user')->orderBy('id')->get(),
            'reportData' => $this->reportData,
        ];
    }
}
