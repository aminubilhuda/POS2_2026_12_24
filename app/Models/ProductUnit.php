<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ProductUnit extends Model
{
    protected $fillable = [
        'product_id',
        'name',
        'barcode',
        'qty_per_unit',
        'sell_price',
        'is_default',
    ];

    protected function casts(): array
    {
        return [
            'qty_per_unit' => 'integer',
            'sell_price' => 'integer',
            'is_default' => 'boolean',
        ];
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }
}
