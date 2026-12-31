# EduDesk Credit Ledger — Phase 1

## Scope

This phase adds the database foundation and transactional service for course-specific student credit balances, plus the first attendance deduction policy. It does not replace Academico enrollment/payment workflows.

## Data model

- `credit_packages`: reusable package definitions; price is stored in minor currency units (for example, cents).
- `credit_accounts`: one account per student and course. The cached balance is updated in the same database transaction as each ledger entry.
- `credit_transactions`: append-only business history. Positive quantities add credits; negative quantities consume them. Each entry has a globally unique idempotency key. Reversals create a new opposite entry and never edit the original.

## Service

Use `App\Services\CreditLedgerService`:

- `grant(..., 'purchase'|'gift'|'transfer_in'|'refund'|'adjustment', ...)`
- `consume(...)`
- `reverse($transactionId, ...)`
- `balance($student, $course)`

Quantities support two decimal places. The service rejects zero quantities, duplicate keys with different payloads, and negative resulting balances.

## Important integration constraints

- Current confirmed policy: Present (attendance type 1) deducts exactly 1 credit; Late (type 2), Excused Absence (type 3), and Unexcused Absence (type 4) do not deduct automatically. Unexcused absence is intentionally not assigned a deduction rule yet.
- Attendance changes are synchronized through an explicitly registered listener. A unique `attendance_credit_states` row prevents repeated saves from creating duplicate deductions; changing away from Present appends a reversal, and changing back to Present creates a new deduction.
- If a Present record has no available credit, attendance is still recorded and a single open `credit_exceptions` item is created. A later top-up plus attendance resynchronization can resolve it; changing attendance away from Present cancels the open exception.
- The Filament attendance update wraps the attendance write and its synchronous ledger update in one database transaction.
- Course transfer must create paired `transfer_out` and `transfer_in` entries in one transaction; it must not rewrite historical attendance.
- Do not hard-delete accounts or transactions. Corrections use reversals.
- The unique idempotency key protects retries; the unique `reversal_of_id` prevents reversing the same original entry twice.
- `lockForUpdate()` is used for account mutation. SQLite does not provide row-level locking in the same way as MariaDB, so SQLite concurrency behavior must be tested separately before release.

## Current status

Implemented in this branch: schema, Eloquent models, ledger service, attendance synchronization listener, atomic Filament attendance update, insufficient-balance exceptions, and feature tests. Migration execution and automated test results are still pending CI.


## Teacher-facing credit ledger page

The Filament administration page `CreditLedgerManagement` is auto-discovered under Administration > Credit Ledger. It is restricted to users with the existing `enrollments.edit` permission.

Available operations:
- Select a student and course; courses are filtered to active enrollments plus courses with an existing credit account.
- Create an invoice for an active credit package; credits are granted only after the invoice is fully paid.
- Record gift credits.
- Record positive or negative manual adjustments; a reason is mandatory and a debit cannot make the balance negative.
- View the current balance and the latest 50 append-only transactions.

Important boundary: this page records credit quantities and ledger notes. It is not yet a cash register, invoice, receipt, payment reconciliation, or refund workflow. Those must be implemented separately so money amounts and credit quantities cannot be conflated.


Ledger integrity safeguards:
- Credit account and credit transaction Eloquent models are read-only outside the ledger service.
- Credit transaction updates and deletes are rejected; corrections must append reversal entries.
- Manual account debits are recorded as signed adjustment entries and cannot overdraw the account.
- Non-present attendance that has never affected the ledger does not receive a financial-state row, so unrelated historical attendance deletion is not blocked. Once an attendance has created a ledger state or exception, its audit link is retained.


## Credit package administration

The Settings > Credit Packages resource lets an institution administrator create and edit packages with a name, included credit quantity, list price, optional validity days, and active/inactive status. Package records live in the tenant's application database, following the existing tenant database switch.

When a package is selected for an invoice-backed purchase:
- The package must be active.
- The granted credit quantity must exactly match the package definition.
- The transaction stores a snapshot of the package name, list price in minor currency units, and configured currency code.
- Reversals retain the same package snapshot.
- The package list price is reference data for the invoice-first sale workflow; the package administration form itself does not collect money.
- Validity days are currently descriptive metadata; automatic expiry enforcement is not implemented.
- Package deletion is intentionally not offered, and the transaction foreign key protects packages referenced by historical ledger rows.

The teacher-facing Credit Ledger page lists active packages when recording a purchase and shows the immutable package snapshot in transaction history.


## Invoice-backed credit package sales

The Credit Ledger page now offers an invoice-first workflow for a selected active package:
- Select a student, course, and package, then create a package invoice.
- The institution must enable the existing Accounting module and configure at least one invoice type; the package workflow requires the user's existing `invoices.edit` permission.
- The invoice uses the existing Academico invoice type, invoice numbering, invoice detail, payment, and PDF infrastructure.
- The invoice detail stores the package name and price at issue time. A separate `credit_package_sales` row links that exact invoice line to the student, course, and immutable package/credit/price/currency snapshots.
- Partial payment does not grant credits. When the invoice status becomes paid, the Invoice model triggers `CreditPackageSaleService`, which appends one purchase transaction using a stable invoice-detail idempotency key.
- Repeated payment saves or repeated synchronization do not double-grant credits.
- Package changes or deactivation after invoice issue do not change the invoice snapshot or block credit issuance for that already-issued invoice.
- If a paid invoice later becomes unpaid/partially paid or is canceled, the sale is marked `review_required`; the ledger is deliberately not reversed automatically because some of those credits may already have been consumed. Staff see a warning in the Credit Ledger page.
- This workflow requires at least one configured invoice type and a positive package price. Free credits should be recorded as gifts, not as zero-value package invoices.
- A `review_required` package sale can be reversed from the Credit Ledger page with a mandatory reason, provided the remaining balance can cover the reversal. Cash refunds are recorded separately through the invoice payment refund action.


## Payment refund register

Refunds are append-only records linked to the original payment and invoice:
- A refund records amount in minor currency units, date, refund method, external reference, mandatory reason, operator, and a unique idempotency key.
- The original payment row is preserved. Refund records cannot be updated or deleted, and a payment with a recorded refund cannot be deleted from the invoice payment table.
- Invoice paid and remaining balances are calculated net of recorded refunds. A payment cannot be edited below the total already refunded against it.
- A refund cannot exceed the unrefunded amount of its original payment. Duplicate requests with the same idempotency key return the original refund record.
- The invoice payment table provides a Record refund action and displays refund history.
- When a refund makes a paid package invoice no longer fully paid, the linked package sale enters `review_required`. The credit ledger is not automatically debited because some credits may already have been consumed; an authorized operator must separately review and reverse credits where possible.
- This is an auditable manual refund register. It does not call a bank, card processor, or payment gateway and does not prove that cash has moved; staff must execute the refund through the institution's actual payment channel.


## Business dashboard and reporting

The Reports > Business Dashboard page provides a date-filtered management summary and CSV export.

Financial definitions are intentionally separate:
- **Invoices issued**: non-canceled invoice line totals (including line tax) for invoices whose issue date is in the selected period. This is billed value, not cash income.
- **Cash received**: payment records whose payment date is in the selected period; legacy payments without a payment date use their creation date.
- **Cash refunded**: append-only refund records whose refund date is in the selected period.
- **Net cash movement**: cash received during the period minus cash refunds recorded during the period.
- **Net paid on period invoices** and **receivable on period invoices**: current all-time payment/refund position of invoices issued during the selected period. These are not period cash-flow values.
- **Credits granted, gifts and consumed**: credit quantities, not money. Consumption is net of reversals of consumption entries.
- **Current credit balance**: live balance snapshot across all student/course accounts, not a historical balance as of the selected end date.
- Course credit overview shows accounts with balances, distinct students, net credit consumption during the period, and current balances.

The dashboard is restricted to users with the existing `reports.view` permission. CSV export uses UTF-8 with BOM for spreadsheet compatibility. It does not yet provide per-teacher profitability, student lifetime value, renewal rate, or full cash allocation by course for ordinary (non-package) invoices.


## Student-to-student credit transfers

The Credit Ledger page now supports transferring credits between two different students within the selected course:
- The sender must have enough available credits; transfers cannot create credits or make a balance negative.
- One transfer register row links the sender and receiver, course, quantity, operator, reason, and both ledger transaction IDs.
- The sender receives a negative `transfer_out` entry and the receiver receives a positive `transfer_in` entry. Both entries and the transfer register are written in one database transaction.
- A stable transfer idempotency key prevents duplicate transfers on retries. Reusing the key for a different student, course, or quantity is rejected.
- The receiving student must already be enrolled in the selected course or have an existing credit account.
- A transfer can only be reversed as a pair. The receiver's incoming credits are reversed first; if the receiver has already spent them, the reversal is blocked and the sender is not credited back. Individual transfer ledger rows cannot be reversed independently.
- The source account's earlier purchase, attendance, and consumption history is not rewritten. Transfers are separate from cash refunds and package-sale reversals.
- This first transfer workflow is same-course only. Cross-course conversion, transfer fees, and transfer approval workflows are not implemented.


## Student business analysis

The Reports > Student Business Analysis page provides an all-time profile for one selected student:
- Financial totals include the student's own non-canceled package-sale and enrollment invoice lines. If an invoice contains lines for multiple students or products, its payments and refunds are allocated pro rata by each student's line value. This is an estimate because the source application does not allocate each payment to individual invoice lines. Invoice issue value, allocated cash received, allocated cash refunded, net paid, and current receivable are kept separate.
- Enrollment counts and first/most-recent enrollment dates are based on the student's enrollment records. The active count uses Academico enrollment status IDs 1 and 2.
- Credit activity separates purchased, gifted, net consumed, transferred in/out, and net manual adjustments. Reversals are netted against their original transaction type.
- Current credit balance is the live sum of the student's course accounts. Course-level balances are listed separately.
- Gross package credits originally issued count package-sale records that have a linked purchase transaction, including sales later placed in review or reversed; this is a historical gross figure, not the student's current package balance.
- Financial totals cover only invoices linked to the student through the two supported paths above. Other invoice types not linked through an enrollment line or credit-package sale are not attributed to the student by this report. Receivable and credit balances are current snapshots.


## Feature test coverage status

The branch defines 43 feature test methods across six test files: 16 ledger, 4 attendance synchronization, 10 package-sale/refund, 4 business reporting, 7 credit transfer, and 2 student business analysis tests. These are authored test cases only; execution, migration validation, Pint, SQLite concurrency, and MariaDB tenancy checks remain pending CI and local PHP 8.5 validation.
