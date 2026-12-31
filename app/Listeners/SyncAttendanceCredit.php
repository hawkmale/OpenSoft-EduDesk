<?php

namespace App\Listeners;

use App\Events\AttendanceSavedEvent;
use App\Services\CreditLedgerService;

class SyncAttendanceCredit
{
    public function __construct(private CreditLedgerService $ledger)
    {
    }

    public function handle(AttendanceSavedEvent $event): void
    {
        $this->ledger->syncAttendance($event->attendance);
    }
}
