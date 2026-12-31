# EduDesk Credit Ledger — Phase 1

## Scope

This phase adds the database foundation and transactional service for course-specific student credit balances. It does not yet change attendance behavior or replace Academico enrollment/payment workflows.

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

- Do not connect attendance automatically until the institution's absence, leave, late-arrival, make-up and refund policies are configurable.
- Attendance and the corresponding credit transaction must ultimately commit or roll back together.
- Course transfer must create paired `transfer_out` and `transfer_in` entries in one transaction; it must not rewrite historical attendance.
- Do not hard-delete accounts or transactions. Corrections use reversals.
- The unique idempotency key protects retries; the unique `reversal_of_id` prevents reversing the same original entry twice.
- `lockForUpdate()` is used for account mutation. SQLite does not provide row-level locking in the same way as MariaDB, so SQLite concurrency behavior must be tested separately before release.

## Current status

Schema and service implementation only. No attendance listener, UI, migration run, or automated test execution is claimed in this phase.
