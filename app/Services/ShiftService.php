<?php

namespace App\Services;

use App\Models\Expense;
use App\Models\ReceivablePayment;
use App\Models\Sale;
use App\Models\SalePayment;
use App\Models\SaleReturn;
use App\Models\Shift;
use App\Models\User;
use Illuminate\Validation\ValidationException;

class ShiftService
{
    public function currentShift(User $user): ?Shift
    {
        return Shift::query()
            ->where('user_id', $user->id)
            ->whereNull('closed_at')
            ->latest('opened_at')
            ->first();
    }

    public function openShift(User $user, int $openingCash, ?string $note = null): Shift
    {
        if ($this->currentShift($user)) {
            throw ValidationException::withMessages([
                'shift' => ['Anda masih memiliki shift yang aktif. Tutup shift terlebih dahulu.'],
            ]);
        }

        return Shift::create([
            'user_id' => $user->id,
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

        // Cash receivable settlements collected during this shift
        $cashReceivables = (int) ReceivablePayment::query()
            ->where('shift_id', $shift->id)
            ->whereHas('paymentMethod', fn ($q) => $q->where('type', 'cash'))
            ->sum('amount');

        // Cash refunds / voids given out during this shift
        $cashRefunds = (int) SaleReturn::query()
            ->where('shift_id', $shift->id)
            ->where('refund_method', 'cash')
            ->sum('refund_amount');

        // Expenses taken from cash drawer during this shift
        $cashExpenses = (int) Expense::query()
            ->where('shift_id', $shift->id)
            ->where('from_cash_drawer', true)
            ->sum('amount');

        $expectedCash = $shift->opening_cash + $cashReceivedNet + $cashReceivables - $cashRefunds - $cashExpenses;

        return [
            'shift_id' => $shift->id,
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
            'shift' => $shift->fresh('user'),
            'summary' => $summary,
        ];
    }
}
