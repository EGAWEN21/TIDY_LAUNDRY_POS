<?php

namespace Tests\Feature;

use App\Actions\Payments\ProcessPaymentAction;
use App\Models\Order;
use App\Models\Permission;
use App\Models\User;
use App\Models\UserRole;
use App\Models\UserRolePermission;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

class ProcessPaymentActionTest extends TestCase
{
    use DatabaseTransactions;

    public function test_direct_action_requires_payment_create_permission(): void
    {
        $user = $this->createStaff([]);
        $order = $this->createOrder($user);
        $this->actingAs($user);

        $this->expectException(HttpException::class);

        ProcessPaymentAction::execute($order, 10, '1');
    }

    public function test_direct_action_rejects_an_unsupported_payment_type(): void
    {
        $user = $this->createStaff(['payment_create']);
        $order = $this->createOrder($user);
        $this->actingAs($user);

        try {
            ProcessPaymentAction::execute($order, 10, '99');
            $this->fail('An unsupported payment type was accepted.');
        } catch (ValidationException $exception) {
            $this->assertSame(
                ['The selected payment type is invalid.'],
                $exception->errors()['payment_type']
            );
        }

        $this->assertDatabaseMissing('payments', ['order_id' => $order->id]);
    }

    public function test_direct_action_rejects_a_zero_payment(): void
    {
        $user = $this->createStaff(['payment_create']);
        $order = $this->createOrder($user);
        $this->actingAs($user);

        try {
            ProcessPaymentAction::execute($order, 0, '1');
            $this->fail('A zero payment was accepted.');
        } catch (ValidationException $exception) {
            $this->assertSame(
                ['Payment amount must not be zero.'],
                $exception->errors()['payment_error']
            );
        }

        $this->assertDatabaseMissing('payments', ['order_id' => $order->id]);
    }

    public function test_direct_action_rounds_payment_half_up_to_two_decimals(): void
    {
        $user = $this->createStaff(['payment_create']);
        $order = $this->createOrder($user);
        $this->actingAs($user);

        $payment = ProcessPaymentAction::execute($order, 10.005, '5', 'Bank receipt');

        $this->assertEquals(10.01, $payment->received_amount);
        $this->assertSame(5, $payment->payment_type);
        $this->assertSame($order->customer_id, $payment->customer_id);
        $this->assertSame('Bank receipt', $payment->payment_note);
    }

    private function createStaff(array $permissionNames): User
    {
        $role = UserRole::forceCreate(['name' => 'Payment Action Role '.Str::uuid()]);

        foreach ($permissionNames as $permissionName) {
            $permission = Permission::where('name', $permissionName)->firstOrFail();
            UserRolePermission::forceCreate([
                'name' => $permission->name,
                'permission_name' => $permission->name,
                'role_id' => $role->id,
                'permission_id' => $permission->id,
            ]);
        }

        return User::create([
            'name' => 'Payment Action Staff',
            'email' => Str::uuid().'@example.com',
            'password' => bcrypt('password'),
            'user_type' => 2,
            'role_id' => $role->id,
            'is_active' => 1,
        ]);
    }

    private function createOrder(User $owner): Order
    {
        return Order::create([
            'order_number' => 'PAY-'.Str::random(10),
            'customer_name' => 'Payment Customer',
            'order_date' => now(),
            'delivery_date' => now()->addDay(),
            'total' => 100,
            'status' => 0,
            'created_by' => $owner->id,
        ]);
    }
}
