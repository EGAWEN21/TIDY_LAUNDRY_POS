<?php

namespace Tests\Feature\Livewire;

use App\Livewire\Orders\OrderStatusScreen;
use App\Livewire\Orders\OrdersList;
use App\Livewire\Orders\ViewOrder;
use App\Models\Order;
use App\Models\Payment;
use App\Models\Permission;
use App\Models\User;
use App\Models\UserRole;
use App\Models\UserRolePermission;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Tests\TestCase;

class OrderMutationAuthorizationTest extends TestCase
{
    use DatabaseTransactions;

    public function test_order_list_access_does_not_permit_opening_the_payment_mutation(): void
    {
        $user = $this->createStaff(['order_list']);
        $order = $this->createOrder($user);

        Livewire::actingAs($user)
            ->test(OrdersList::class)
            ->call('payment', $order->id)
            ->assertForbidden();
    }

    public function test_order_delete_cannot_target_an_order_outside_staff_visibility(): void
    {
        $user = $this->createStaff(['order_list', 'order_delete']);
        $otherUser = $this->createStaff([]);
        $hiddenOrder = $this->createOrder($otherUser);

        try {
            Livewire::actingAs($user)
                ->test(OrdersList::class)
                ->call('deleteOrder', $hiddenOrder->id);

            $this->fail('A hidden order was resolved for deletion.');
        } catch (ModelNotFoundException $exception) {
            $this->assertSame(Order::class, $exception->getModel());
        }

        $this->assertNotSoftDeleted($hiddenOrder);
    }

    public function test_bulk_delete_is_atomic_when_selection_contains_a_hidden_order(): void
    {
        $user = $this->createStaff(['order_list', 'bulk_order_delete']);
        $otherUser = $this->createStaff([]);
        $visibleOrder = $this->createOrder($user);
        $hiddenOrder = $this->createOrder($otherUser);

        Livewire::actingAs($user)
            ->test(OrdersList::class)
            ->set('selectedOrders', [$visibleOrder->id, $hiddenOrder->id])
            ->call('bulkDelete')
            ->assertStatus(404);

        $this->assertNotSoftDeleted($visibleOrder);
        $this->assertNotSoftDeleted($hiddenOrder);
    }

    public function test_order_status_change_cannot_target_an_order_outside_staff_visibility(): void
    {
        $user = $this->createStaff(['order_list', 'order_status_change']);
        $otherUser = $this->createStaff([]);
        $hiddenOrder = $this->createOrder($otherUser);

        try {
            Livewire::actingAs($user)
                ->test(OrdersList::class)
                ->call('changeOrderStatus', $hiddenOrder->id, 1);

            $this->fail('A hidden order was resolved for a status change.');
        } catch (ModelNotFoundException $exception) {
            $this->assertSame(Order::class, $exception->getModel());
        }

        $this->assertSame(0, $hiddenOrder->fresh()->status);
    }

    public function test_order_status_change_permission_does_not_permit_voiding(): void
    {
        $user = $this->createStaff(['order_list', 'order_status_change']);
        $order = $this->createOrder($user);

        Livewire::actingAs($user)
            ->test(OrdersList::class)
            ->call('changeOrderStatus', $order->id, 4)
            ->assertForbidden();

        $this->assertSame(0, $order->fresh()->status);
    }

    public function test_order_void_permission_allows_returned_transition(): void
    {
        $user = $this->createStaff(['order_list', 'order_status_change', 'order_void']);
        $order = $this->createOrder($user);

        Livewire::actingAs($user)
            ->test(OrdersList::class)
            ->call('changeOrderStatus', $order->id, 4)
            ->assertOk();

        $this->assertSame(4, $order->fresh()->status);
    }

    public function test_status_screen_cannot_target_an_order_outside_staff_visibility(): void
    {
        $user = $this->createStaff(['order_status_change']);
        $otherUser = $this->createStaff([]);
        $hiddenOrder = $this->createOrder($otherUser);

        try {
            Livewire::actingAs($user)
                ->test(OrderStatusScreen::class)
                ->call('changestatus', $hiddenOrder->id, 'processing');

            $this->fail('The status screen resolved a hidden order.');
        } catch (ModelNotFoundException $exception) {
            $this->assertSame(Order::class, $exception->getModel());
        }

        $this->assertSame(0, $hiddenOrder->fresh()->status);
    }

    public function test_status_screen_rechecks_permission_after_mount(): void
    {
        $user = $this->createStaff(['order_status_change']);
        $order = $this->createOrder($user);
        $component = Livewire::actingAs($user)->test(OrderStatusScreen::class);

        UserRolePermission::where('role_id', $user->role_id)
            ->where('permission_name', 'order_status_change')
            ->delete();

        $component->call('changestatus', $order->id, 'processing')->assertNotFound();

        $this->assertSame(0, $order->fresh()->status);
    }

    public function test_status_screen_rejects_an_unknown_client_status(): void
    {
        $user = $this->createStaff(['order_status_change']);
        $order = $this->createOrder($user);

        Livewire::actingAs($user)
            ->test(OrderStatusScreen::class)
            ->call('changestatus', $order->id, 'client-controlled-status')
            ->assertStatus(422);

        $this->assertSame(0, $order->fresh()->status);
    }

    public function test_bulk_status_change_is_atomic_when_selection_contains_a_hidden_order(): void
    {
        $user = $this->createStaff(['order_list', 'order_status_change', 'bulk_order_status_change']);
        $otherUser = $this->createStaff([]);
        $visibleOrder = $this->createOrder($user);
        $hiddenOrder = $this->createOrder($otherUser);

        Livewire::actingAs($user)
            ->test(OrdersList::class)
            ->set('selectedOrders', [$visibleOrder->id, $hiddenOrder->id])
            ->call('bulkChangeStatus', 1)
            ->assertStatus(404);

        $this->assertSame(0, $visibleOrder->fresh()->status);
        $this->assertSame(0, $hiddenOrder->fresh()->status);
    }

    public function test_bulk_merge_is_atomic_when_selection_contains_a_hidden_order(): void
    {
        $user = $this->createStaff(['order_list', 'order_merge']);
        $otherUser = $this->createStaff([]);
        $visibleOrder = $this->createOrder($user);
        $hiddenOrder = $this->createOrder($otherUser);

        Livewire::actingAs($user)
            ->test(OrdersList::class)
            ->set('selectedOrders', [$visibleOrder->id, $hiddenOrder->id])
            ->call('bulkMerge')
            ->assertStatus(404);

        $this->assertDatabaseHas('orders', ['id' => $visibleOrder->id]);
        $this->assertDatabaseHas('orders', ['id' => $hiddenOrder->id]);
    }

    public function test_receipt_email_cannot_disclose_an_order_outside_staff_visibility(): void
    {
        $user = $this->createStaff(['order_list']);
        $otherUser = $this->createStaff([]);
        $hiddenOrder = $this->createOrder($otherUser);

        $this->assertHiddenOrderCallFails($user, 'sendReceiptEmail', $hiddenOrder->id);
    }

    public function test_receipt_sms_cannot_disclose_an_order_outside_staff_visibility(): void
    {
        $user = $this->createStaff(['order_list']);
        $otherUser = $this->createStaff([]);
        $hiddenOrder = $this->createOrder($otherUser);

        $this->assertHiddenOrderCallFails($user, 'sendReceiptSMS', $hiddenOrder->id);
    }

    public function test_whatsapp_receipt_url_cannot_disclose_an_order_outside_staff_visibility(): void
    {
        $user = $this->createStaff(['order_list']);
        $otherUser = $this->createStaff([]);
        $hiddenOrder = $this->createOrder($otherUser);

        $this->assertHiddenOrderCallFails($user, 'getWhatsAppReceiptUrl', $hiddenOrder->id);
    }

    public function test_payment_permission_is_rechecked_after_the_component_is_mounted(): void
    {
        $user = $this->createStaff(['order_list', 'payment_create']);
        $order = $this->createOrder($user);
        $component = Livewire::actingAs($user)
            ->test(OrdersList::class)
            ->call('payment', $order->id)
            ->set('balance', 10)
            ->set('payment_mode', '1');

        UserRolePermission::where('role_id', $user->role_id)
            ->where('permission_name', 'payment_create')
            ->delete();

        $component->call('addPayment')->assertForbidden();

        $this->assertDatabaseMissing('payments', ['order_id' => $order->id]);
    }

    public function test_staff_deactivation_blocks_a_subsequent_livewire_payment_request(): void
    {
        $user = $this->createStaff(['order_list', 'payment_create']);
        $order = $this->createOrder($user);
        $component = Livewire::actingAs($user)
            ->test(OrdersList::class)
            ->call('payment', $order->id)
            ->set('balance', 10)
            ->set('payment_mode', '1');

        $user->update(['is_active' => 0]);

        $component->call('addPayment')->assertForbidden();

        $this->assertDatabaseMissing('payments', ['order_id' => $order->id]);
    }

    public function test_payment_create_permission_does_not_permit_a_refund(): void
    {
        $user = $this->createStaff(['order_list', 'payment_create']);
        $order = $this->createOrder($user);
        $this->createPayment($order, $user, 120);

        Livewire::actingAs($user)
            ->test(OrdersList::class)
            ->call('payment', $order->id)
            ->set('balance', -10)
            ->set('payment_mode', '1')
            ->call('addPayment')
            ->assertForbidden();

        $this->assertDatabaseMissing('payments', [
            'order_id' => $order->id,
            'received_amount' => -10,
        ]);
    }

    public function test_refund_permission_allows_a_valid_refund(): void
    {
        $user = $this->createStaff(['order_list', 'payment_create', 'payment_refund']);
        $order = $this->createOrder($user);
        $this->createPayment($order, $user, 120);

        Livewire::actingAs($user)
            ->test(OrdersList::class)
            ->call('payment', $order->id)
            ->set('balance', -10)
            ->set('payment_mode', '1')
            ->call('addPayment')
            ->assertOk();

        $this->assertDatabaseHas('payments', [
            'order_id' => $order->id,
            'received_amount' => -10,
            'created_by' => $user->id,
        ]);
    }

    public function test_order_view_access_does_not_permit_adding_a_payment(): void
    {
        $user = $this->createStaff(['order_view']);
        $order = $this->createOrder($user);

        Livewire::actingAs($user)
            ->test(ViewOrder::class, ['id' => $order->id])
            ->set('paid_amount', 10)
            ->set('payment_type', '1')
            ->call('addPayment')
            ->assertForbidden();

        $this->assertDatabaseMissing('payments', ['order_id' => $order->id]);
    }

    public function test_order_view_access_does_not_permit_delivery_date_changes(): void
    {
        $user = $this->createStaff(['order_view']);
        $order = $this->createOrder($user);
        $originalDate = $order->delivery_date;

        Livewire::actingAs($user)
            ->test(ViewOrder::class, ['id' => $order->id])
            ->set('current_delivery_date', now()->addWeek()->toDateString())
            ->call('changeDeliveryDate')
            ->assertForbidden();

        $this->assertEquals($originalDate, $order->fresh()->delivery_date);
    }

    private function assertHiddenOrderCallFails(User $user, string $method, int $orderId): void
    {
        try {
            Livewire::actingAs($user)
                ->test(OrdersList::class)
                ->call($method, $orderId);

            $this->fail("A hidden order was resolved by {$method}.");
        } catch (ModelNotFoundException $exception) {
            $this->assertSame(Order::class, $exception->getModel());
        }
    }

    private function createStaff(array $permissionNames): User
    {
        $role = UserRole::forceCreate(['name' => 'Order Role '.Str::uuid()]);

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
            'name' => 'Order Staff',
            'email' => Str::uuid().'@example.com',
            'password' => bcrypt('password'),
            'user_type' => 2,
            'role_id' => $role->id,
            'is_active' => 1,
        ]);
    }

    private function createPayment(Order $order, User $creator, float $amount): Payment
    {
        return Payment::create([
            'payment_date' => now()->toDateString(),
            'order_id' => $order->id,
            'received_amount' => $amount,
            'payment_type' => '1',
            'created_by' => $creator->id,
        ]);
    }

    private function createOrder(User $owner): Order
    {
        return Order::create([
            'order_number' => 'AUTH-'.Str::random(10),
            'order_date' => now(),
            'delivery_date' => now()->addDay(),
            'total' => 100,
            'status' => 0,
            'created_by' => $owner->id,
        ]);
    }
}
