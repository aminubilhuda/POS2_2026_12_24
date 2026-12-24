<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;

class NumberGenerator
{
    public function next(string $table, string $prefix, string $column = 'number'): string
    {
        $datePart = now()->format('Ymd');
        $fullPrefix = "{$prefix}-{$datePart}-";

        $last = DB::table($table)
            ->where($column, 'like', $fullPrefix.'%')
            ->orderByDesc($column)
            ->value($column);

        $seq = 1;
        if (is_string($last) && str_starts_with($last, $fullPrefix)) {
            $seq = ((int) substr($last, strlen($fullPrefix))) + 1;
        }

        return $fullPrefix.str_pad((string) $seq, 4, '0', STR_PAD_LEFT);
    }
}
