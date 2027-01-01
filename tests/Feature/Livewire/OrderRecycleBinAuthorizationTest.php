<?php

namespace Tests\Feature\Livewire;

use App\Livewire\Settings\RecycleBin;
use App\Models\Customer;
use App\Models\Order;
use App\Models\Permission;
use App\Models\User;
use App\Models\UserRole;
use App\Models\UserRolePermission;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Tests\TestCase;

class OrderRecycleBinAuthorizationTest extends TestCase
{
    use DatabaseTransactions;

    public function test_recycle_bin_lists_only_trashed_orders_inside_staff_visibility(): void
    {
        $user = $this->createStaff(['order_restore']);
        $otherUser = $this->createStaff([]);
        $visibleOrder = $this->createTrashedOrder($user);
        $hiddenOrder = $this->createTrashedOrder($otherUser);

        Livewire::actingAs($user)
            ->test(RecycleBin::class)
            ->assertSet('orders', function ($orders) use ($visibleOrder, $hiddenOrder) {
                return $orders->modelKeys() === [$visibleOrder->id]
                    && !$orders->contains('id', $hiddenOrder->id);
            });
    }

    public function test_bulk_restore_is_atomic_when_selection_contains_a_hidden_order(): void
    {
        $user = $this->createStaff(['order_restore']);
        $otherUser = $this->createStaff([]);
        $visibleOrder = $this->createTrashedOrder($user);
        $hiddenOrder = $this->createTrashedOrder($otherUser);

        Livewire::actingAs($user)
            ->test(RecycleBin::class)
            ->set('selectedItems', [$visibleOrder->id, $hiddenOrder->id])
            ->call('bulkRestore')
            ->assertStatus(404);

        $this->assertSoftDeleted($visibleOrder);
        $this->assertSoftDeleted($hiddenOrder);
    }

    public function test_bulk_force_delete_is_atomic_when_selection_contains_a_hidden_order(): void
    {
        $user = $this->createStaff(['order_force_delete']);
        $otherUser = $this->createStaff([]);
        $visibleOrder = $this->createTrashedOrder($user);
        $hiddenOrder = $this->createTrashedOrder($otherUser);

        Livewire::actingAs($user)
            ->test(RecycleBin::class)
            ->set('selectedItems', [$visibleOrder->id, $hiddenOrder->id])
            ->call('bulkForceDelete')
            ->assertStatus(404);

        $this->assertSoftDeleted($visibleOrder);
        $this->assertSoftDeleted($hiddenOrder);
    }

    public function test_empty_order_recycle_bin_permanently_deletes_only_visible_orders(): void
    {
        $user = $this->createStaff(['order_force_delete']);
        $otherUser = $this->createStaff([]);
        $visibleOrder = $this->createTrashedOrder($user);
        $hiddenOrder = $this->createTrashedOrder($otherUser);

        Livewire::actingAs($user)
            ->test(RecycleBin::class)
            ->call('emptyRecycleBin')
            ->assertStatus(200);

        $this->assertDatabaseMissing('orders', ['id' => $visibleOrder->id]);
        $this->assertSoftDeleted($hiddenOrder);
    }

    public function test_client_cannot_switch_to_a_recycle_bin_family_without_its_permission(): void
    {
        $user = $this->createStaff(['order_restore']);

        Livewire::actingAs($user)
            ->test(RecycleBin::class)
            ->call('switchTab', 'customers')
            ->assertForbidden();
    }

    public function test_customer_search_does_not_escape_customer_visibility(): void
    {
        $user = $this->createStaff(['customer_restore']);
        $otherUser = $this->createStaff([]);
        $visibleCustomer = $this->createTrashedCustomer($user, 'Visible Customer', '1111111111');
        $hiddenCustomer = $this->createTrashedCustomer($otherUser, 'Hidden Customer', '9999999999');

        Livewire::actingAs($user)
            ->test(RecycleBin::class)
            ->set('search_query', '9999999999')
            ->assertSet('customers', function ($customers) use ($visibleCustomer, $hiddenCustomer) {
                return !$customers->contains('id', $visibleCustomer->id)
                    && !$customers->contains('id', $hiddenCustomer->id);
            });
    }

    public function test_customer_restore_is_atomic_when_selection_contains_a_hidden_customer(): void
    {
        $user = $this->createStaff(['customer_restore']);
        $otherUser = $this->createStaff([]);
        $visibleCustomer = $this->createTrashedCustomer($user);
        $hiddenCustomer = $this->createTrashedCustomer($otherUser);

        Livewire::actingAs($user)
            ->test(RecycleBin::class)
            ->set('selectedItems', [$visibleCustomer->id, $hiddenCustomer->id])
            ->call('bulkRestore')
            ->assertNotFound();

        $this->assertSoftDeleted($visibleCustomer);
        $this->assertSoftDeleted($hiddenCustomer);
    }

    public function test_staff_force_delete_cannot_target_a_soft_deleted_administrator(): void
    {
        $user = $this->createStaff(['user_force_delete']);
        $staff = $this->createStaff([]);
        $staff->delete();
        $administrator = User::create([
            'name' => 'Deleted Administrator',
            'email' => Str::uuid().'@example.com',
            'password' => bcrypt('password'),
            'user_type' => 1,
            'is_active' => 1,
        ]);
        $administrator->delete();

        Livewire::actingAs($user)
            ->test(RecycleBin::class)
            ->set('selectedItems', [$staff->id, $administrator->id])
            ->call('bulkForceDelete')
            ->assertNotFound();

        $this->assertSoftDeleted($staff);
        $this->assertSoftDeleted($administrator);
    }

    private function createStaff(array $permissionNames): User
    {
        $role = UserRole::forceCreate(['name' => 'Recycle Role '.Str::uuid()]);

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
            'name' => 'Recycle Staff',
            'email' => Str::uuid().'@example.com',
            'password' => bcrypt('password'),
            'user_type' => 2,
            'role_id' => $role->id,
            'is_active' => 1,
        ]);
    }

    private function createTrashedOrder(User $owner): Order
    {
        $order = Order::create([
            'order_number' => 'RECYCLE-'.Str::random(10),
            'order_date' => now(),
            'delivery_date' => now()->addDay(),
            'total' => 100,
            'status' => 0,
            'created_by' => $owner->id,
        ]);
        $order->delete();

        return $order;
    }

    private function createTrashedCustomer(
        User $owner,
        string $name = 'Recycle Customer',
        ?string $phone = null,
    ): Customer {
        $customer = Customer::create([
            'name' => $name,
            'phone' => $phone ?? Str::random(10),
            'is_active' => 1,
            'created_by' => $owner->id,
        ]);
        $customer->delete();

        return $customer;
    }
}
