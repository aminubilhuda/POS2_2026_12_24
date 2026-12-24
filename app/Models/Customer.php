<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class Customer extends Model
{
    use SoftDeletes;

    protected $fillable = [
        'name',
        'phone',
        'address',
        'credit_limit',
    ];

    protected function casts(): array
    {
        return [
            'credit_limit' => 'integer',
        ];
    }

    public function sales(): HasMany
    {
        return $this->hasMany(Sale::class);
    }

    public function receivablePayments(): HasMany
    {
        return $this->hasMany(ReceivablePayment::class);
    }

    public function outstandingDebt(): int
    {
        return (int) SalePayment::query()
            ->whereHas('sale', fn ($q) => $q->where('customer_id', $this->id)->whereNotIn('status', ['held', 'void']))
            ->whereHas('paymentMethod', fn ($q) => $q->where('type', 'credit'))
            ->whereNull('settled_at')
            ->get()
            ->sum(fn (SalePayment $p) => max(0, $p->amount - $p->paid_amount));
    }
}
