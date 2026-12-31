<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use LogicException;

class CreditAccount extends Model
{
    protected $guarded = ['id'];

    protected static function booted(): void
    {
        static::updating(function (CreditAccount $account): void {
            if ($account->isDirty('balance')) {
                throw new LogicException('Credit balances can only be changed through CreditLedgerService.');
            }
        });
    }

    protected function casts(): array
    {
        return ['balance' => 'decimal:2'];
    }

    public function student(): BelongsTo
    {
        return $this->belongsTo(Student::class);
    }

    public function course(): BelongsTo
    {
        return $this->belongsTo(Course::class);
    }

    public function transactions(): HasMany
    {
        return $this->hasMany(CreditTransaction::class)->orderBy('id');
    }
}
