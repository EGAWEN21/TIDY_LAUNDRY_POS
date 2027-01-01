<?php

namespace App\Actions\Payments;

use App\Models\Payment;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class VoidPaymentAction
{
    public static function execute(Payment $payment, string $reason): Payment
    {
        abort_unless(Auth::check() && Auth::user()->hasPermission('payment_void'), 403);

        $reason = trim($reason);
        if ($reason === '' || mb_strlen($reason) > 1000) {
            throw ValidationException::withMessages([
                'void_reason' => 'A void reason between 1 and 1000 characters is required.',
            ]);
        }

        return DB::transaction(function () use ($payment, $reason) {
            $query = Payment::query()->lockForUpdate();
            $viewableIds = Auth::user()->getViewableCustomerUserIds();

            if ($viewableIds !== 'all') {
                $query->whereHas('customer', function ($customerQuery) use ($viewableIds) {
                    $customerQuery->whereIn('created_by', $viewableIds);
                });
            }

            $original = $query->findOrFail($payment->id);

            if ($original->reverses_payment_id !== null) {
                throw ValidationException::withMessages([
                    'void_reason' => 'A payment reversal cannot itself be voided.',
                ]);
            }

            if (Payment::query()->where('reverses_payment_id', $original->id)->exists()) {
                throw ValidationException::withMessages([
                    'void_reason' => 'This payment has already been voided.',
                ]);
            }

            return Payment::create([
                'reverses_payment_id' => $original->id,
                'payment_date' => now(),
                'customer_id' => $original->customer_id,
                'customer_name' => $original->customer_name,
                'order_id' => $original->order_id,
                'received_amount' => -$original->received_amount,
                'payment_type' => $original->payment_type,
                'payment_note' => 'Void reversal for payment #'.$original->id,
                'void_reason' => $reason,
                'financial_year_id' => resolveFinancialYearId(now()->toDateString()),
                'created_by' => Auth::id(),
            ]);
        });
    }
}
