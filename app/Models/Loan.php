<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Loan extends Model
{
    protected $fillable = [
        'user_id', 'idempotency_key', 'borrower_name', 'borrower_phone', 'due_date',
    ];

    protected function casts(): array
    {
        return ['due_date' => 'date'];
    }

    public function items(): HasMany
    {
        return $this->hasMany(LoanItem::class);
    }
}
