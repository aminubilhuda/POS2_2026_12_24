<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class PaymentMethod extends Model
{
    protected $fillable = [
        'name',
        'type',
        'detail',
        'is_active',
        'sort',
    ];

    protected function casts(): array
    {
        return [
            'detail' => 'array',
            'is_active' => 'boolean',
            'sort' => 'integer',
        ];
    }
}
