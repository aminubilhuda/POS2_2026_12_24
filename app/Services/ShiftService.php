<?php

namespace App\Services;

use App\Models\Expense;
use App\Models\ReceivablePayment;
use App\Models\Sale;
use App\Models\SaleReturn;
use App\Models\Shift;
use App\Models\Terminal;
use App\Models\User;
use Illuminate\Validation\ValidationException;

class ShiftService
{
    public function resolveTerminal(?int $terminalId = null): ?Terminal
    {
        if ($terminalId) {
            return Terminal::query()->whereKey($terminalId)->where('is_active', true)->first();
        }

        return Terminal::query()->where('is_active', true)->orderBy('id')->first();
    }

    public function currentShift(User $user, ?int $terminalId = null): ?Shift
    {
        $query = Shift::query()
            ->where('user_id', $user->id)
            ->whereNull('closed_at');

        if ($terminalId) {
            $onTerminal = (clone $query)->where('terminal_id', $terminalId)->latest('opened_at')->first();
            if ($onTerminal) {
                return $onTerminal;
            }
        }

        return $query->latest('opened_at')->first();
    }

    public function openShift(User $user, int $openingCash, ?string $note = null, ?int $terminalId = null): Shift
    {
        if ($this->currentShift($user)) {
            throw ValidationException::withMessages([
                'shift' => ['Anda masih memiliki shift yang aktif. Tutup shift terlebih dahulu.'],
            ]);
        }

        $terminal = $this->resolveTerminal($terminalId);
        if ($terminalId && ! $terminal) {
            throw ValidationException::withMessages([
                'terminal_id' => ['Terminal kasir tidak ditemukan atau sedang nonaktif.'],
            ]);
        }

        if ($terminal) {
            $occupied = Shift::query()
                ->with('user:id,name')
                ->where('terminal_id', $terminal->id)
                ->whereNull('closed_at')
                ->first();

            if ($occupied) {
                $byName = $occupied->user?->name ?? 'kasir lain';
                throw ValidationException::withMessages([
                    'terminal_id' => ["Terminal {$terminal->name} ({$terminal->code}) sedang dipakai shift aktif milik {$byName}."],
                ]);
            }

            $terminal->update(['last_seen_at' => now()]);
        }

        return Shift::create([
            'user_id' => $user->id,
            'terminal_id' => $terminal?->id,
            'opening_cash' => max(0, $openingCash),
            'opened_at' => now(),
            'note' => $note,
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    public function summarizeShift(Shift $shift): array
    {
        $shift->loadMissing('terminal:id,code,name');

        $allShiftSales = Sale::query()
            ->with('payments.paymentMethod')
            ->where('shift_id', $shift->id)
            ->where('status', '!=', Sale::STATUS_HELD)
            ->get();

        $activeSales = $allShiftSales->where('status', '!=', Sale::STATUS_VOID);

        $byMethod = [];
        $cashReceivedNet = 0;

        foreach ($allShiftSales as $sale) {
            $changeRemaining = $sale->change_amount;

            foreach ($sale->payments as $payment) {
                $methodName = $payment->paymentMethod?->name ?? 'Lainnya';
                $methodType = $payment->paymentMethod?->type ?? 'other';

                $netAmount = $payment->amount;
                if ($methodType === 'cash' && $changeRemaining > 0) {
                    $deduct = min($netAmount, $changeRemaining);
                    $netAmount -= $deduct;
                    $changeRemaining -= $deduct;
                }

                if ($methodType === 'cash') {
                    $cashReceivedNet += $netAmount;
                }

                if ($sale->status === Sale::STATUS_VOID) {
                    continue;
                }

                if (! isset($byMethod[$methodName])) {
                    $byMethod[$methodName] = [
                        'name' => $methodName,
                        'type' => $methodType,
                        'total' => 0,
                        'count' => 0,
                    ];
                }

                $byMethod[$methodName]['total'] += $netAmount;
                $byMethod[$methodName]['count'] += 1;
            }
        }

        $cashReceivables = (int) ReceivablePayment::query()
            ->where('shift_id', $shift->id)
            ->whereHas('paymentMethod', fn ($q) => $q->where('type', 'cash'))
            ->sum('amount');

        $cashRefunds = (int) SaleReturn::query()
            ->where('shift_id', $shift->id)
            ->where('refund_method', 'cash')
            ->sum('refund_amount');

        $cashExpenses = (int) Expense::query()
            ->where('shift_id', $shift->id)
            ->where('from_cash_drawer', true)
            ->sum('amount');

        $expectedCash = $shift->opening_cash + $cashReceivedNet + $cashReceivables - $cashRefunds - $cashExpenses;

        return [
            'shift_id' => $shift->id,
            'terminal' => $shift->terminal ? [
                'id' => $shift->terminal->id,
                'code' => $shift->terminal->code,
                'name' => $shift->terminal->name,
            ] : null,
            'opening_cash' => $shift->opening_cash,
            'sales_count' => $activeSales->count(),
            'sales_total' => (int) $activeSales->sum('total'),
            'by_payment_method' => array_values($byMethod),
            'cash_sales_net' => $cashReceivedNet,
            'cash_receivables' => $cashReceivables,
            'cash_refunds' => $cashRefunds,
            'cash_expenses' => $cashExpenses,
            'expected_cash' => $expectedCash,
        ];
    }

    public function closeShift(Shift $shift, int $closingCash, ?string $note = null): array
    {
        if ($shift->closed_at !== null) {
            throw ValidationException::withMessages([
                'shift' => ['Shift ini sudah ditutup.'],
            ]);
        }

        $summary = $this->summarizeShift($shift);
        $expectedCash = $summary['expected_cash'];
        $difference = $closingCash - $expectedCash;

        $shift->update([
            'closing_cash' => $closingCash,
            'expected_cash' => $expectedCash,
            'cash_difference' => $difference,
            'closed_at' => now(),
            'note' => $note ?? $shift->note,
        ]);

        return [
            'shift' => $shift->fresh(['user:id,name,username', 'terminal:id,code,name']),
            'summary' => $summary,
        ];
    }
}
