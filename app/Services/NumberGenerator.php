<?php

namespace App\Services;

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

class NumberGenerator
{
    /**
     * Concurrency-safe sequential document number generator.
     * Supports terminal-scoped prefixes (e.g. TRX-K1-20261224-0001) and locks
     * `document_sequences` row via lockForUpdate() so simultaneous checkouts across
     * multiple LAN cashiers never collide.
     */
    public function next(string $table, string $prefix, string $column = 'number', ?string $terminalCode = null): string
    {
        $datePart = now()->format('Ymd');
        $cleanCode = $terminalCode ? strtoupper(preg_replace('/[^A-Za-z0-9]/', '', $terminalCode)) : '';
        $fullPrefix = $cleanCode !== ''
            ? "{$prefix}-{$cleanCode}-{$datePart}-"
            : "{$prefix}-{$datePart}-";

        $scopeKey = rtrim($fullPrefix, '-');

        $seq = $this->incrementSequence($scopeKey, $table, $column, $fullPrefix);

        return $fullPrefix.str_pad((string) $seq, 4, '0', STR_PAD_LEFT);
    }

    private function incrementSequence(string $scopeKey, string $table, string $column, string $fullPrefix): int
    {
        $row = DB::table('document_sequences')
            ->where('scope_key', $scopeKey)
            ->lockForUpdate()
            ->first();

        if ($row) {
            $next = ((int) $row->last_number) + 1;
            DB::table('document_sequences')
                ->where('id', $row->id)
                ->update(['last_number' => $next, 'updated_at' => now()]);

            return $next;
        }

        // Seed initial sequence from existing records if any
        $last = DB::table($table)
            ->where($column, 'like', $fullPrefix.'%')
            ->orderByDesc($column)
            ->value($column);

        $initial = 1;
        if (is_string($last) && str_starts_with($last, $fullPrefix)) {
            $initial = ((int) substr($last, strlen($fullPrefix))) + 1;
        }

        try {
            DB::table('document_sequences')->insert([
                'scope_key' => $scopeKey,
                'last_number' => $initial,
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            return $initial;
        } catch (QueryException) {
            // Another concurrent terminal inserted the scope row simultaneously; re-lock & increment
            $locked = DB::table('document_sequences')
                ->where('scope_key', $scopeKey)
                ->lockForUpdate()
                ->first();

            $next = ((int) ($locked?->last_number ?? $initial)) + 1;
            if ($locked) {
                DB::table('document_sequences')
                    ->where('id', $locked->id)
                    ->update(['last_number' => $next, 'updated_at' => now()]);
            }

            return $next;
        }
    }
}
