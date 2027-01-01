<?php

namespace Tests\Feature\Livewire;

use App\Livewire\Customers\CustomersList;
use App\Livewire\Customers\Partials\CustomerInvoice;
use App\Livewire\Customers\Partials\CustomerPayments;
use App\Models\Customer;
use App\Models\Order;
use App\Models\Permission;
use App\Models\User;
use App\Models\UserRole;
use App\Models\UserRolePermission;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Str;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Livewire;
use Tests\TestCase;

class CustomerMutationAuthorizationTest extends TestCase
{
    use DatabaseTransactions;

    public function test_customer_list_access_does_not_permit_customer_creation(): void
    {
        $user = $this->createStaff(['customer_list']);

        Livewire::actingAs($user)
            ->test(CustomersList::class)
            ->set('name', 'Unauthorized Customer')
            ->set('phone', '555-unauthorized-create')
            ->call('store')
            ->assertForbidden();

        $this->assertDatabaseMissing('customers', ['phone' => '555-unauthorized-create']);
    }

    public function test_customer_list_access_does_not_permit_customer_deletion(): void
    {
        $user = $this->createStaff(['customer_list']);
        $customer = $this->createCustomer($user, '555-denied-delete');

        Livewire::actingAs($user)
            ->test(CustomersList::class)
            ->call('delete', $customer->id)
            ->assertForbidden();

        $this->assertNotSoftDeleted($customer);
    }

    public function test_customer_update_rejects_wire_level_target_substitution(): void
    {
        $user = $this->createStaff(['customer_list', 'customer_edit']);
        $otherUser = $this->createStaff(['customer_list']);
        $visibleCustomer = $this->createCustomer($user, '555-visible-customer');
        $hiddenCustomer = $this->createCustomer($otherUser, '555-hidden-customer');

        try {
            Livewire::actingAs($user)
                ->test(CustomersList::class)
                ->call('edit', $visibleCustomer->id)
                ->set('customer_id', $hiddenCustomer->id);

            $this->fail('A locked customer target accepted a wire-level substitution.');
        } catch (CannotUpdateLockedPropertyException $exception) {
            $this->assertSame('customer_id', $exception->property);
        }

        $this->assertDatabaseHas('customers', [
            'id' => $visibleCustomer->id,
            'name' => $visibleCustomer->name,
            'phone' => '555-visible-customer',
        ]);
        $this->assertDatabaseHas('customers', [
            'id' => $hiddenCustomer->id,
            'name' => $hiddenCustomer->name,
            'phone' => '555-hidden-customer',
        ]);
    }

    public function test_customer_invoice_cannot_mount_a_customer_outside_staff_visibility(): void
    {
        $user = $this->createStaff(['customer_view', 'payment_create']);
        $otherUser = $this->createStaff([]);
        $hiddenCustomer = $this->createCustomer($otherUser, '555-hidden-invoice');

        try {
            Livewire::actingAs($user)
                ->test(CustomerInvoice::class, ['customer' => $hiddenCustomer]);

            $this->fail('The invoice child mounted a hidden customer.');
        } catch (ModelNotFoundException $exception) {
            $this->assertSame(Customer::class, $exception->getModel());
        }
    }

    public function test_customer_payments_cannot_mount_a_customer_outside_staff_visibility(): void
    {
        $user = $this->createStaff(['customer_view']);
        $otherUser = $this->createStaff([]);
        $hiddenCustomer = $this->createCustomer($otherUser, '555-hidden-payments');

        try {
            Livewire::actingAs($user)
                ->test(CustomerPayments::class, ['customer' => $hiddenCustomer]);

            $this->fail('The payment-history child mounted a hidden customer.');
        } catch (ModelNotFoundException $exception) {
            $this->assertSame(Customer::class, $exception->getModel());
        }
    }

    public function test_customer_payments_rechecks_view_permission_after_mount(): void
    {
        $user = $this->createStaff(['customer_view']);
        $customer = $this->createCustomer($user, '555-payments-revoked');
        $component = Livewire::actingAs($user)
            ->test(CustomerPayments::class, ['customer' => $customer]);

        UserRolePermission::where('role_id', $user->role_id)
            ->where('permission_name', 'customer_view')
            ->delete();

        $component->call('reloadOrders')->assertNotFound();
    }

    public function test_customer_view_access_does_not_permit_invoice_payment(): void
    {
        $user = $this->createStaff(['customer_view']);
        $customer = $this->createCustomer($user, '555-payment-denied');
        $order = $this->createOrder($user, $customer);

        Livewire::actingAs($user)
            ->test(CustomerInvoice::class, ['customer' => $customer])
            ->call('payment', $order->id)
            ->assertForbidden();

        $this->assertDatabaseMissing('payments', ['order_id' => $order->id]);
    }

    public function test_customer_invoice_payment_cannot_target_another_customers_order(): void
    {
        $user = $this->createStaff(['customer_view', 'payment_create']);
        $visibleCustomer = $this->createCustomer($user, '555-visible-invoice');
        $otherCustomer = $this->createCustomer($user, '555-other-invoice');
        $otherOrder = $this->createOrder($user, $otherCustomer);

        try {
            Livewire::actingAs($user)
                ->test(CustomerInvoice::class, ['customer' => $visibleCustomer])
                ->call('payment', $otherOrder->id);

            $this->fail('The invoice child resolved another customer\'s order.');
        } catch (ModelNotFoundException $exception) {
            $this->assertSame(Order::class, $exception->getModel());
        }

        $this->assertDatabaseMissing('payments', ['order_id' => $otherOrder->id]);
    }

    public function test_customer_invoice_rechecks_payment_permission_after_opening_payment(): void
    {
        $user = $this->createStaff(['customer_view', 'payment_create']);
        $customer = $this->createCustomer($user, '555-payment-revoked');
        $order = $this->createOrder($user, $customer);
        $component = Livewire::actingAs($user)
            ->test(CustomerInvoice::class, ['customer' => $customer])
            ->call('payment', $order->id)
            ->set('balance', 10)
            ->set('payment_mode', '1');

        UserRolePermission::where('role_id', $user->role_id)
            ->where('permission_name', 'payment_create')
            ->delete();

        $component->call('addPayment')->assertForbidden();

        $this->assertDatabaseMissing('payments', ['order_id' => $order->id]);
    }

    public function test_non_admin_customer_list_does_not_expose_the_staff_catalog(): void
    {
        $user = $this->createStaff(['customer_list']);

        Livewire::actingAs($user)
            ->test(CustomersList::class)
            ->assertSet('staffs', fn ($staffs) => $staffs->isEmpty());
    }

    private function createStaff(array $permissionNames): User
    {
        $role = UserRole::forceCreate(['name' => 'Customer Role '.Str::uuid()]);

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
            'name' => 'Customer Staff',
            'email' => Str::uuid().'@example.com',
            'password' => bcrypt('password'),
            'user_type' => 2,
            'role_id' => $role->id,
            'is_active' => 1,
        ]);
    }

    private function createOrder(User $owner, Customer $customer): Order
    {
        return Order::create([
            'order_number' => 'CUSTOMER-AUTH-'.Str::random(8),
            'order_date' => now(),
            'delivery_date' => now()->addDay(),
            'customer_id' => $customer->id,
            'customer_name' => $customer->name,
            'total' => 100,
            'status' => 0,
            'created_by' => $owner->id,
        ]);
    }

    private function createCustomer(User $owner, string $phone): Customer
    {
        return Customer::create([
            'name' => 'Customer '.$phone,
            'phone' => $phone,
            'is_active' => 1,
            'created_by' => $owner->id,
        ]);
    }
}
