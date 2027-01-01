<?php

namespace App\Actions\Payments;

use App\Models\Order;
use App\Models\Payment;
use Illuminate\Validation\ValidationException;
use Carbon\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

class ProcessPaymentAction
{
    /**
     * Safely process a payment or refund for an order.
     * Throws ValidationException if the transaction is mathematically invalid.
     */
    public static function execute(Order $order, float $amountToPay, string $paymentType, ?string $note = null): Payment
    {
        abort_unless(Auth::check() && Auth::user()->hasPermission('payment_create'), 403);

        if (! is_finite($amountToPay)) {
            throw ValidationException::withMessages(['payment_error' => 'Payment amount must be a finite number.']);
        }

        $amountToPay = round($amountToPay, 2, PHP_ROUND_HALF_UP);
        if ($amountToPay === 0.0) {
            throw ValidationException::withMessages(['payment_error' => 'Payment amount must not be zero.']);
        }

        if (! ctype_digit($paymentType) || ! in_array((int) $paymentType, [1, 2, 3, 4, 5], true)) {
            throw ValidationException::withMessages(['payment_type' => 'The selected payment type is invalid.']);
        }

        if ($amountToPay < 0) {
            abort_unless(Auth::user()->hasPermission('payment_refund'), 403);
        }

        return DB::transaction(function () use ($order, $amountToPay, $paymentType, $note): Payment {
            $lockedOrder = Order::query()->lockForUpdate()->findOrFail($order->getKey());
            $totalPaid = Payment::query()
                ->where('order_id', $lockedOrder->id)
                ->lockForUpdate()
                ->get(['received_amount'])
                ->sum('received_amount');
            $remainingBalance = round((float) $lockedOrder->total - (float) $totalPaid, 2, PHP_ROUND_HALF_UP);

            if ($remainingBalance < 0) {
                if ($amountToPay > 0) {
                    throw ValidationException::withMessages(['payment_error' => 'Cannot accept payment. Store owes a refund of '.getFormattedCurrency(abs($remainingBalance)).'. Please enter a negative amount to issue a refund.']);
                }
                if ($amountToPay < $remainingBalance) {
                    throw ValidationException::withMessages(['payment_error' => 'Refund amount cannot exceed the owed balance of '.getFormattedCurrency(abs($remainingBalance)).'.']);
                }
            } else {
                if ($amountToPay < 0) {
                    throw ValidationException::withMessages(['payment_error' => 'Cannot issue a refund. Customer owes a balance of '.getFormattedCurrency($remainingBalance).'.']);
                }
                if ($amountToPay > $remainingBalance) {
                    throw ValidationException::withMessages(['payment_error' => 'Paid Amount cannot be greater than remaining balance ('.getFormattedCurrency($remainingBalance).').']);
                }
            }

            if ((int) $lockedOrder->status === 4 && $amountToPay > 0) {
                throw ValidationException::withMessages(['payment_error' => 'Cannot accept payment for a Returned/Voided order.']);
            }

            $postingDate = Carbon::today()->toDateString();

            return Payment::create([
                'payment_date' => $postingDate,
                'customer_id' => $lockedOrder->customer_id,
                'customer_name' => $lockedOrder->customer_name,
                'order_id' => $lockedOrder->id,
                'payment_type' => (int) $paymentType,
                'payment_note' => $note,
                'financial_year_id' => resolveFinancialYearId($postingDate),
                'received_amount' => $amountToPay,
                'created_by' => Auth::id(),
            ]);
        });
    }
}
