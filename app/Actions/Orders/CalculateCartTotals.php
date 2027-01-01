<?php

namespace App\Actions\Orders;

use App\DTOs\CartItemData;
use App\Models\MasterSettings;
use Illuminate\Support\Collection;

/**
 * Class CalculateCartTotals
 *
 * Handles the strict mathematical computation of cart totals and taxes.
 * This class ensures 100% parity between the Offline Vue PWA math and the Online Livewire math.
 */
class CalculateCartTotals
{
    /**
     * Execute the mathematical calculation.
     *
     * @param Collection<int, CartItemData>|array $cartItems
     * @param float $addonTotal
     * @param float $discount
     * @return array
     */
    public static function execute($cartItems, float $addonTotal = 0, float $discount = 0): array
    {
        $settings = (new MasterSettings())->siteData();
        $taxPercentage = self::money((float) ($settings['default_tax_percentage'] ?? 0));
        $taxType = (int) ($settings['default_tax_mode'] ?? 1); // 1 = Exclusive, 2 = Inclusive

        if ($taxPercentage < 0 || ! in_array($taxType, [1, 2], true)) {
            throw new \InvalidArgumentException('Tax settings are invalid.');
        }
        if (! is_finite($addonTotal) || $addonTotal < 0) {
            throw new \InvalidArgumentException('Addon total must be a finite, non-negative amount.');
        }
        if (! is_finite($discount) || $discount < 0) {
            throw new \InvalidArgumentException('Discount must be a finite, non-negative amount.');
        }

        $subTotal = 0.0;
        foreach ($cartItems as $item) {
            $price = $item instanceof CartItemData
                ? $item->service_price
                : (float) ($item['price'] ?? 0);
            $quantity = $item instanceof CartItemData
                ? $item->service_quantity
                : (int) ($item['quantity'] ?? 1);

            if (! is_finite($price) || $price < 0 || $quantity <= 0) {
                throw new \InvalidArgumentException('Cart lines require a finite, non-negative price and positive quantity.');
            }

            $subTotal = self::money($subTotal + self::money(self::money($price) * $quantity));
        }

        $addonTotal = self::money($addonTotal);
        $grossTotal = self::money($subTotal + $addonTotal);

        if ($taxType === 2) {
            $taxFree = $grossTotal * (100 / (100 + $taxPercentage));
            $taxAmount = self::money($grossTotal - $taxFree);
            $taxableAmount = self::money($grossTotal - $taxAmount);
            $preDiscountTotal = $grossTotal;
        } else {
            $taxAmount = self::money($grossTotal * ($taxPercentage / 100));
            $taxableAmount = $grossTotal;
            $preDiscountTotal = self::money($grossTotal + $taxAmount);
        }

        $discount = min(self::money($discount), $preDiscountTotal);
        $finalTotal = self::money($preDiscountTotal - $discount);

        return [
            'sub_total' => $subTotal,
            'addon_total' => $addonTotal,
            'discount' => $discount,
            'tax_percentage' => $taxPercentage,
            'tax_amount' => $taxAmount,
            'tax_type' => $taxType,
            'taxable_amount' => $taxableAmount,
            'total' => $finalTotal,
        ];
    }

    private static function money(float $amount): float
    {
        if (! is_finite($amount)) {
            throw new \InvalidArgumentException('Money values must be finite.');
        }

        return round($amount, 2, PHP_ROUND_HALF_UP);
    }
}
