<?php

namespace App\Filament\Pages;

use App\Services\BusinessReportService;
use BackedEnum;
use Carbon\Carbon;
use Filament\Notifications\Notification;
use Illuminate\Contracts\Support\Htmlable;
use InvalidArgumentException;
use Symfony\Component\HttpFoundation\StreamedResponse;

class BusinessDashboard extends ReportPage
{
    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-chart-bar-square';

    protected static ?int $navigationSort = 805;

    protected string $view = 'filament.pages.business-dashboard';

    public string $dateFrom = '';

    public string $dateTo = '';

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
        return __('Business Dashboard');
    }

    public function getTitle(): string|Htmlable
    {
        return __('Business Dashboard');
    }

    public function mount(): void
    {
        parent::mount();
        $this->dateFrom = Carbon::now()->startOfMonth()->toDateString();
        $this->dateTo = Carbon::now()->toDateString();
        $this->loadReport();
    }

    public function updatedDateFrom(): void
    {
        $this->loadReport();
    }

    public function updatedDateTo(): void
    {
        $this->loadReport();
    }

    public function loadReport(): void
    {
        try {
            $this->reportData = app(BusinessReportService::class)->summarize($this->dateFrom, $this->dateTo);
        } catch (InvalidArgumentException $exception) {
            $this->reportData = [];
            Notification::make()
                ->title(__('Invalid report date range'))
                ->body($exception->getMessage())
                ->danger()
                ->send();
        }
    }

    public function exportCsv(): StreamedResponse
    {
        $data = app(BusinessReportService::class)->summarize($this->dateFrom, $this->dateTo);

        return response()->streamDownload(function () use ($data): void {
            $stream = fopen('php://output', 'w');
            fwrite($stream, "\xEF\xBB\xBF");
            fputcsv($stream, [__('EduDesk business report'), $data['from'], $data['to']]);
            fputcsv($stream, [__('Metric'), __('Value')]);
            fputcsv($stream, [__('Invoices issued'), number_format($data['issued_minor'] / 100, 2, '.', '')]);
            fputcsv($stream, [__('Net paid on invoices issued in period'), number_format($data['invoice_net_paid_minor'] / 100, 2, '.', '')]);
            fputcsv($stream, [__('Accounts receivable on period invoices'), number_format($data['receivable_minor'] / 100, 2, '.', '')]);
            fputcsv($stream, [__('Cash received in period'), number_format($data['cash_received_minor'] / 100, 2, '.', '')]);
            fputcsv($stream, [__('Cash refunded in period'), number_format($data['cash_refunded_minor'] / 100, 2, '.', '')]);
            fputcsv($stream, [__('Net cash movement in period'), number_format($data['net_cash_minor'] / 100, 2, '.', '')]);
            fputcsv($stream, [__('Credits granted in period'), $data['credits_granted']]);
            fputcsv($stream, [__('Gift credits in period'), $data['credits_gifted']]);
            fputcsv($stream, [__('Credits consumed in period'), $data['credits_consumed']]);
            fputcsv($stream, [__('Current outstanding credit balance'), $data['current_credit_balance']]);
            fputcsv($stream, []);
            fputcsv($stream, [__('Course'), __('Students with credit accounts'), __('Credits consumed in period'), __('Current credit balance')]);

            foreach ($data['course_rows'] as $row) {
                fputcsv($stream, [$row['course'], $row['students'], $row['consumed'], $row['balance']]);
            }

            fclose($stream);
        }, 'edudesk-business-report-'.$data['from'].'-'.$data['to'].'.csv', [
            'Content-Type' => 'text/csv; charset=UTF-8',
        ]);
    }
}
