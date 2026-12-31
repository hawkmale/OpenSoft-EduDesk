<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use LogicException;

class CreditAccount extends Model
{
    protected $guarded = ['*'];

    protected static function booted(): void
    {
        static::updating(function (): never {
            throw new LogicException('Credit accounts are managed by CreditLedgerService.');
        });

        static::deleting(function (): never {
            throw new LogicException('Credit accounts cannot be deleted.');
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
