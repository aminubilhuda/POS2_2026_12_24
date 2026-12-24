<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Expense extends Model
{
    protected $fillable = [
        'user_id',
        'shift_id',
        'terminal_id',
        'amount',
        'category',
        'note',
        'from_cash_drawer',
        'spent_at',
    ];

    protected function casts(): array
    {
        return [
            'amount' => 'integer',
            'from_cash_drawer' => 'boolean',
            'spent_at' => 'datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function shift(): BelongsTo
    {
        return $this->belongsTo(Shift::class);
    }
}
