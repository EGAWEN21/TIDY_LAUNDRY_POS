<?php

namespace App\Actions\Orders;

use App\DTOs\OrderData;
use App\Models\Order;
use App\Models\OrderDetail;
use App\Models\Payment;
use App\Events\OrderSuccessfullyCreated;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Class CreateOrderAction
 *
 * Securely persists an order to the database using strict DTO contracts.
 * Locks the sequence table to guarantee Order ID uniqueness.
 * Dispatches an asynchronous event for third-party webhooks upon completion.
 */
class CreateOrderAction
{
    /**
     * Execute the secure creation of an order.
     *
     * @param OrderData    $dto               The order data transfer object.
     * @param int          $userId            The user ID creating the order.
     * @param string|null  $orderDateOverride  When accepting a request, pass the acceptance date
     *                                         to override the original request's order_date.
     * @param string|null  $requestedAt        The original request creation timestamp (audit trail).
     *                                         Stored on the order when it originates from a REQ.
     */
    public static function execute(OrderData $dto, int $userId, ?string $orderDateOverride = null, ?string $requestedAt = null): Order
    {
        self::validateSnapshot($dto);

        return DB::transaction(function () use ($dto, $userId, $orderDateOverride, $requestedAt) {
            $effectiveOrderDate = $orderDateOverride ?? $dto->order_date;
            $order_number = self::generateOrderID();

            $order = Order::create([
                'order_number' => $order_number,
                'customer_id' => $dto->customer_id,
                'customer_name' => $dto->customer_name,
                'phone_number' => $dto->phone_number,
                'order_date' => Carbon::parse($effectiveOrderDate)->toDateTimeString(),
                'delivery_date' => Carbon::parse($dto->delivery_date)->toDateTimeString(),
                'sub_total' => $dto->sub_total,
                'addon_total' => $dto->addon_total,
                'discount' => $dto->discount,
                'tax_percentage' => $dto->tax_percentage,
                'tax_amount' => $dto->tax_amount,
                'tax_type' => $dto->tax_type,
                'taxable_amount' => $dto->taxable_amount,
                'total' => $dto->total,
                'note' => $dto->note ?? null,
                'status' => 0, // Hardcoded to 0 to prevent status spoofing from API payload
                'order_type' => 1,
                'created_by' => $userId,
                'financial_year_id' => resolveFinancialYearId($effectiveOrderDate),
                'requested_at' => $requestedAt,
            ]);

            foreach ($dto->details as $detail) {
                OrderDetail::create([
                    'order_id' => $order->id,
                    'service_id' => $detail->service_id,
                    'service_name' => $detail->service_name,
                    'service_type_ids' => $detail->service_type_ids,
                    'service_quantity' => $detail->service_quantity,
                    'service_detail_total' => $detail->service_detail_total,
                    'service_price' => $detail->service_price,
                    'color_code' => $detail->color_code,
                ]);
            }

            if ($dto->addons) {
                foreach ($dto->addons as $addon) {
                    \App\Models\OrderAddonDetail::create([
                        'order_id' => $order->id,
                        'addon_id' => $addon->addon_id,
                        'addon_name' => $addon->addon_name,
                        'addon_price' => $addon->addon_price,
                    ]);
                }
            }

            foreach ($dto->payments as $payment) {
                Payment::create([
                    'payment_date' => $effectiveOrderDate,
                    'customer_id' => $dto->customer_id,
                    'customer_name' => $dto->customer_name,
                    'order_id' => $order->id,
                    'payment_type' => $payment->payment_type,
                    'received_amount' => self::money($payment->amount),
                    'payment_note' => $payment->notes ?? null,
                    'financial_year_id' => resolveFinancialYearId($effectiveOrderDate),
                    'created_by' => $userId,
                ]);
            }

            // 3. Dispatch the Event to handle SMS/WhatsApp asynchronously!
            event(new OrderSuccessfullyCreated($order, $dto->customer_id ?? 0));

            \App\Models\User::pluck('id')->each(fn($id) => \Illuminate\Support\Facades\Cache::forget("dashboard_order_counts_{$id}"));
            return $order;
        });
    }

    private static function validateSnapshot(OrderData $dto): void
    {
        $totalPayments = 0.0;
        foreach ($dto->payments as $payment) {
            if (! is_finite($payment->amount)) {
                throw new \InvalidArgumentException('Creation payment amounts must be finite.');
            }
            if ($payment->amount < 0) {
                throw new \InvalidArgumentException('Negative payment amounts are not allowed when creating an order.');
            }
            if ($payment->amount === 0.0) {
                throw new \InvalidArgumentException('Creation payment amounts must be greater than zero.');
            }
            if (! in_array($payment->payment_type, [1, 2, 3, 4, 5], true)) {
                throw new \InvalidArgumentException('The selected payment type is invalid.');
            }

            $totalPayments = self::money($totalPayments + self::money($payment->amount));
        }

        $orderTotal = self::money($dto->total);
        if ($totalPayments > $orderTotal) {
            throw new \InvalidArgumentException(
                "Total payments ({$totalPayments}) cannot exceed order total ({$orderTotal})."
            );
        }

        if (count($dto->details) === 0) {
            throw new \InvalidArgumentException('An order must contain at least one service line.');
        }

        foreach ($dto->details as $detail) {
            if ($detail->service_quantity <= 0) {
                throw new \InvalidArgumentException('Order line quantities must be positive.');
            }
            if (! is_finite($detail->service_price) || $detail->service_price < 0) {
                throw new \InvalidArgumentException('Order line prices must be finite and non-negative.');
            }
        }
    }

    private static function money(float $amount): float
    {
        if (! is_finite($amount)) {
            throw new \InvalidArgumentException('Money values must be finite.');
        }

        return round($amount, 2, PHP_ROUND_HALF_UP);
    }

    /**
     * Lock the sequence table and generate a race-condition-proof ID.
     */
    private static function generateOrderID(): string
    {
        $code_prefix = 'ORD-';

        $sequence = DB::table('sequences')
            ->where('name', 'order_number')
            ->lockForUpdate()
            ->first();

        // Fallback for fresh installs without sequences
        if (!$sequence) {
            DB::table('sequences')->insert(['name' => 'order_number', 'value' => 1]);
            return $code_prefix . '0001';
        }

        $new_code = $sequence->value + 1;

        DB::table('sequences')
            ->where('name', 'order_number')
            ->update(['value' => $new_code]);

        $new_code_str = str_pad($new_code, 4, "0", STR_PAD_LEFT);
        return $code_prefix . $new_code_str;
    }
}
