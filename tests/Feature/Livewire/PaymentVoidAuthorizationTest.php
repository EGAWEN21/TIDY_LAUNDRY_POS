<?php

namespace Tests\Feature\Livewire;

use App\Actions\Payments\VoidPaymentAction;
use App\Livewire\Payments\PaymentsReceiptView;
use App\Models\Customer;
use App\Models\Order;
use App\Models\Payment;
use App\Models\Permission;
use App\Models\User;
use App\Models\UserRole;
use App\Models\UserRolePermission;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Tests\TestCase;

class PaymentVoidAuthorizationTest extends TestCase
{
    use DatabaseTransactions;

    public function test_payment_list_permission_does_not_permit_voiding(): void
    {
        $user = $this->createStaff(['payment_list']);
        $payment = $this->createPayment($user);

        Livewire::actingAs($user)
            ->test(PaymentsReceiptView::class)
            ->call('openVoid', $payment->id)
            ->assertForbidden();

        $this->assertDatabaseMissing('payments', ['reverses_payment_id' => $payment->id]);
    }

    public function test_payment_void_cannot_target_a_payment_outside_customer_visibility(): void
    {
        $user = $this->createStaff(['payment_list', 'payment_void']);
        $otherUser = $this->createStaff([]);
        $hiddenPayment = $this->createPayment($otherUser);

        try {
            Livewire::actingAs($user)
                ->test(PaymentsReceiptView::class)
                ->call('openVoid', $hiddenPayment->id);

            $this->fail('A hidden payment was resolved for voiding.');
        } catch (ModelNotFoundException $exception) {
            $this->assertSame(Payment::class, $exception->getModel());
        }

        $this->assertDatabaseMissing('payments', ['reverses_payment_id' => $hiddenPayment->id]);
    }

    public function test_payment_void_permission_is_rechecked_after_opening(): void
    {
        $user = $this->createStaff(['payment_list', 'payment_void']);
        $payment = $this->createPayment($user);
        $component = Livewire::actingAs($user)
            ->test(PaymentsReceiptView::class)
            ->call('openVoid', $payment->id)
            ->set('void_reason', 'Duplicate cash receipt');

        UserRolePermission::where('role_id', $user->role_id)
            ->where('permission_name', 'payment_void')
            ->delete();

        $component->call('voidPayment')->assertForbidden();

        $this->assertDatabaseMissing('payments', ['reverses_payment_id' => $payment->id]);
    }

    public function test_valid_void_preserves_original_and_creates_one_audited_reversal(): void
    {
        $user = $this->createStaff(['payment_list', 'payment_void']);
        $payment = $this->createPayment($user, 75.50);

        Livewire::actingAs($user)
            ->test(PaymentsReceiptView::class)
            ->call('openVoid', $payment->id)
            ->set('void_reason', 'Receipt entered twice')
            ->call('voidPayment')
            ->assertHasNoErrors();

        $payment->refresh();
        $reversal = Payment::where('reverses_payment_id', $payment->id)->sole();

        $this->assertSame(75.50, (float) $payment->received_amount);
        $this->assertSame(-75.50, (float) $reversal->received_amount);
        $this->assertSame('Receipt entered twice', $reversal->void_reason);
        $this->assertSame($user->id, $reversal->created_by);
        $this->assertSame($payment->order_id, $reversal->order_id);
        $this->assertSame(0.0, (float) Payment::where('order_id', $payment->order_id)->sum('received_amount'));
    }

    public function test_payment_cannot_be_voided_twice_or_reverse_a_reversal(): void
    {
        $user = $this->createStaff(['payment_list', 'payment_void']);
        $payment = $this->createPayment($user);
        $this->actingAs($user);
        $reversal = VoidPaymentAction::execute($payment, 'Original correction');

        foreach ([$payment, $reversal] as $target) {
            try {
                VoidPaymentAction::execute($target, 'Not allowed');
                $this->fail('An ineligible payment was voided.');
            } catch (ValidationException $exception) {
                $this->assertArrayHasKey('void_reason', $exception->errors());
            }
        }

        $this->assertSame(1, Payment::where('reverses_payment_id', $payment->id)->count());
        $this->assertDatabaseMissing('payments', ['reverses_payment_id' => $reversal->id]);
    }

    private function createStaff(array $permissionNames): User
    {
        $role = UserRole::forceCreate(['name' => 'Payment Void Role '.Str::uuid()]);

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
            'name' => 'Payment Staff',
            'email' => Str::uuid().'@example.com',
            'password' => bcrypt('password'),
            'user_type' => 2,
            'role_id' => $role->id,
            'is_active' => 1,
        ]);
    }

    private function createPayment(User $owner, float $amount = 50): Payment
    {
        $customer = Customer::create([
            'name' => 'Payment Customer',
            'phone' => Str::random(10),
            'is_active' => 1,
            'created_by' => $owner->id,
        ]);
        $order = Order::create([
            'order_number' => 'VOID-'.Str::random(10),
            'order_date' => now(),
            'delivery_date' => now()->addDay(),
            'customer_id' => $customer->id,
            'customer_name' => $customer->name,
            'total' => 100,
            'status' => 0,
            'created_by' => $owner->id,
        ]);

        return Payment::create([
            'payment_date' => now(),
            'customer_id' => $customer->id,
            'customer_name' => $customer->name,
            'order_id' => $order->id,
            'received_amount' => $amount,
            'payment_type' => 1,
            'payment_note' => 'Original receipt',
            'created_by' => $owner->id,
        ]);
    }
}
