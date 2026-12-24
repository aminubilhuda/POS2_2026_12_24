<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Sale extends Model
{
    public const STATUS_HELD = 'held';
    public const STATUS_COMPLETED = 'completed';
    public const STATUS_VOID = 'void';
    public const STATUS_PARTIAL_RETURN = 'partial_return';
    public const STATUS_RETURNED = 'returned';

    protected $fillable = [
        'number',
        'shift_id',
        'terminal_id',
        'user_id',
        'customer_id',
        'subtotal',
        'discount',
        'tax',
        'tax_rate',
        'rounding',
        'total',
        'paid_amount',
        'change_amount',
        'status',
        'note',
        'completed_at',
    ];

    protected function casts(): array
    {
        return [
            'subtotal' => 'integer',
            'discount' => 'integer',
            'tax' => 'integer',
            'tax_rate' => 'float',
            'rounding' => 'integer',
            'total' => 'integer',
            'paid_amount' => 'integer',
            'change_amount' => 'integer',
            'completed_at' => 'datetime',
        ];
    }

    public function shift(): BelongsTo
    {
        return $this->belongsTo(Shift::class);
    }

    public function terminal(): BelongsTo
    {
        return $this->belongsTo(Terminal::class)->withTrashed();
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    public function items(): HasMany
    {
        return $this->hasMany(SaleItem::class);
    }

    public function payments(): HasMany
    {
        return $this->hasMany(SalePayment::class);
    }

    public function returns(): HasMany
    {
        return $this->hasMany(SaleReturn::class);
    }
}
