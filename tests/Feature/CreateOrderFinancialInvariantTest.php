<?php

namespace Tests\Feature;

use App\Actions\Orders\CreateOrderAction;
use App\DTOs\OrderData;
use App\Models\Order;
use App\Models\Service;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\TestCase;

class CreateOrderFinancialInvariantTest extends TestCase
{
    use DatabaseTransactions;

    public function test_empty_order_is_rejected_before_persistence(): void
    {
        $orderCount = Order::count();

        try {
            CreateOrderAction::execute($this->dto(details: []), $this->userId());
            $this->fail('An empty order was accepted.');
        } catch (\InvalidArgumentException $exception) {
            $this->assertSame('An order must contain at least one service line.', $exception->getMessage());
        }

        $this->assertSame($orderCount, Order::count());
    }

    public function test_non_positive_creation_quantity_is_rejected(): void
    {
        $details = $this->validDetails();
        $details[0]['service_quantity'] = 0;

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Order line quantities must be positive.');

        CreateOrderAction::execute($this->dto(details: $details), $this->userId());
    }

    public function test_unsupported_creation_payment_type_is_rejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('The selected payment type is invalid.');

        CreateOrderAction::execute($this->dto(payments: [[
            'payment_type' => 99,
            'amount' => 10,
        ]]), $this->userId());
    }

    public function test_creation_overpayment_comparison_uses_half_up_values(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Total payments (10.01) cannot exceed order total (10).');

        CreateOrderAction::execute($this->dto(payments: [[
            'payment_type' => 1,
            'amount' => 10.005,
        ]]), $this->userId());
    }

    private function dto(?array $details = null, array $payments = []): OrderData
    {
        return OrderData::from([
            'order_date' => now()->toDateString(),
            'delivery_date' => now()->addDay()->toDateString(),
            'sub_total' => 10.0,
            'addon_total' => 0.0,
            'discount' => 0.0,
            'tax_percentage' => 0.0,
            'tax_amount' => 0.0,
            'tax_type' => 1,
            'taxable_amount' => 10.0,
            'total' => 10.0,
            'details' => $details ?? $this->validDetails(),
            'addons' => [],
            'payments' => $payments,
        ]);
    }

    private function validDetails(): array
    {
        $service = Service::create([
            'service_name' => 'Boundary Wash',
            'is_active' => 1,
            'icon' => 'default.png',
        ]);

        return [[
            'service_id' => $service->id,
            'service_name' => 'Boundary Type',
            'service_quantity' => 1,
            'service_price' => 10.0,
            'service_detail_total' => 10.0,
        ]];
    }

    private function userId(): int
    {
        return User::firstOrFail()->id;
    }
}
