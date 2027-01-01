<?php

namespace Tests\Feature\Livewire;

use Tests\TestCase;
use Livewire\Livewire;
use App\Livewire\Orders\PosScreen;
use App\Models\User;
use App\Models\Customer;
use App\Models\Service;
use App\Models\ServiceType;
use App\Models\PosDraft;
use App\Models\Order;
use App\Models\OrderRequest;
use App\Models\Permission;
use App\Models\UserRole;
use App\Models\UserRolePermission;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\HttpException;

class PosScreenTest extends TestCase
{
    use DatabaseTransactions;

    public function test_it_calculates_totals_correctly_when_updating_cart(): void
    {
        $user = User::first();
        PosDraft::where('user_id', $user->id)->delete();

        $customer = Customer::create([
            'name' => 'John Doe',
            'phone' => '1234567890',
            'email' => 'john@example.com',
            'is_active' => 1
        ]);

        $service = Service::create([
            'service_name' => 'Test Wash',
            'is_active' => 1,
            'icon' => 'default.png'
        ]);

        $serviceType = ServiceType::create([
            'service_type_name' => 'Premium',
            'is_active' => 1
        ]);

        \App\Models\ServiceDetail::create([
            'service_id' => $service->id,
            'service_type_id' => $serviceType->id,
            'service_price' => 50.0
        ]);

        Livewire::actingAs($user)
            ->test(PosScreen::class)
            ->set('customer_query', '1234567890')
            ->call('selectCustomer', $customer->id)
            ->call('selectService', $service->id)
            ->call('addItem')
            ->call('calculateTotal')
            ->assertSet('sub_total', 50.0);
    }

    public function test_it_automatically_saves_a_draft(): void
    {
        $user = User::first();
        PosDraft::where('user_id', $user->id)->delete();

        $service = Service::create([
            'service_name' => 'Test Dry',
            'is_active' => 1,
            'icon' => 'default.png'
        ]);

        $serviceType = ServiceType::create([
            'service_type_name' => 'Premium Dry',
            'is_active' => 1
        ]);

        \App\Models\ServiceDetail::create([
            'service_id' => $service->id,
            'service_type_id' => $serviceType->id,
            'service_price' => 50.0
        ]);

        Livewire::actingAs($user)
            ->test(PosScreen::class)
            ->call('selectService', $service->id)
            ->call('addItem');
        // calculateTotal is called inside addItem

        $this->assertDatabaseHas('pos_drafts', [
            'user_id' => $user->id
        ]);
    }

    public function test_it_rejects_payment_amounts_above_the_current_balance(): void
    {
        $user = User::firstOrFail();
        PosDraft::where('user_id', $user->id)->delete();
        [$service, $serviceType] = $this->createCartItem(100);

        Livewire::actingAs($user)
            ->test(PosScreen::class)
            ->call('selectService', $service->id)
            ->call('addItem')
            ->set('payment_amount', 111)
            ->call('add_payment')
            ->assertHasErrors(['payment_amount']);
    }

    public function test_it_keeps_a_valid_partial_payment_in_component_state(): void
    {
        $user = User::firstOrFail();
        PosDraft::where('user_id', $user->id)->delete();
        [$service, $serviceType] = $this->createCartItem(100);

        Livewire::actingAs($user)
            ->test(PosScreen::class)
            ->call('selectService', $service->id)
            ->call('addItem')
            ->set('payment_amount', 40)
            ->set('payment_type', 1)
            ->set('notes', 'Deposit')
            ->call('add_payment')
            ->assertHasNoErrors()
            ->assertSet('payments.0.amount', 40)
            ->assertSet('payments.0.payment_type', 1)
            ->assertSet('payments.0.notes', 'Deposit');
    }

    public function test_it_blocks_new_orders_without_the_order_create_permission(): void
    {
        $role = UserRole::forceCreate(['name' => 'No Order Create']);
        $user = User::create([
            'name' => 'No Order Create User',
            'email' => 'no-order-create-' . uniqid() . '@example.com',
            'password' => bcrypt('password'),
            'user_type' => 2,
            'role_id' => $role->id,
            'is_active' => 1,
        ]);

        Livewire::actingAs($user)
            ->test(PosScreen::class)
            ->assertForbidden();
    }

    public function test_it_blocks_order_editing_without_the_order_edit_permission(): void
    {
        $role = UserRole::forceCreate(['name' => 'Order Creator']);
        $permission = Permission::where('name', 'order_create')->firstOrFail();
        UserRolePermission::forceCreate([
            'name' => $permission->name,
            'permission_name' => $permission->name,
            'role_id' => $role->id,
            'permission_id' => $permission->id,
        ]);
        $user = User::create([
            'name' => 'Creator',
            'email' => 'creator@example.com',
            'password' => bcrypt('password'),
            'user_type' => 2,
            'role_id' => $role->id,
            'is_active' => 1,
        ]);
        $order = Order::create([
            'order_number' => 'ORD-AUTH',
            'order_date' => now(),
            'delivery_date' => now()->addDay(),
            'total' => 10,
            'status' => 0,
            'created_by' => User::firstOrFail()->id,
        ]);

        Livewire::actingAs($user)
            ->test(PosScreen::class, ['id' => $order->id])
            ->assertForbidden();
    }

    public function test_order_edit_mount_cannot_read_an_order_outside_staff_visibility(): void
    {
        $user = $this->createStaffWithPermissions(['order_edit']);
        $otherUser = $this->createStaffWithPermissions([]);
        $order = $this->createOrderFor($otherUser);

        try {
            Livewire::actingAs($user)->test(PosScreen::class, ['id' => $order->id]);
            $this->fail('A hidden order was loaded into the editor.');
        } catch (ModelNotFoundException $exception) {
            $this->assertSame(Order::class, $exception->getModel());
        }
    }

    public function test_order_edit_permission_is_rechecked_when_saving(): void
    {
        $user = $this->createStaffWithPermissions(['order_edit']);
        $order = $this->createOrderFor($user);
        $component = Livewire::actingAs($user)->test(PosScreen::class, ['id' => $order->id]);

        UserRolePermission::where('role_id', $user->role_id)
            ->where('permission_name', 'order_edit')
            ->delete();

        $component->call('save')->assertForbidden();
        $this->assertSame(10.0, (float) $order->fresh()->total);
    }

    public function test_order_visibility_is_rechecked_when_saving(): void
    {
        $user = $this->createStaffWithPermissions(['order_edit']);
        $otherUser = $this->createStaffWithPermissions([]);
        $order = $this->createOrderFor($user);
        $component = Livewire::actingAs($user)->test(PosScreen::class, ['id' => $order->id]);
        $order->update(['created_by' => $otherUser->id]);

        try {
            $component->call('save');
            $this->fail('An order that left staff visibility was resolved for saving.');
        } catch (ModelNotFoundException $exception) {
            $this->assertSame(Order::class, $exception->getModel());
        }

        $this->assertSame(10.0, (float) $order->fresh()->total);
    }

    public function test_request_edit_permission_is_rechecked_when_saving(): void
    {
        $user = $this->createStaffWithPermissions(['edit_pending_requests']);
        $owner = $this->createStaffWithPermissions([]);
        $request = $this->createOrderRequestFor($owner);
        $this->actingAs($user);
        $component = app(PosScreen::class);
        $component->request_id = $request->id;

        UserRolePermission::where('role_id', $user->role_id)
            ->where('permission_name', 'edit_pending_requests')
            ->delete();

        try {
            $component->save();
            $this->fail('A revoked request editor reached the save workflow.');
        } catch (HttpException $exception) {
            $this->assertSame(403, $exception->getStatusCode());
        }

        $this->assertDatabaseHas('order_requests', ['id' => $request->id, 'created_by' => $owner->id]);
    }

    public function test_request_ownership_is_rechecked_when_saving(): void
    {
        $user = $this->createStaffWithPermissions([]);
        $otherUser = $this->createStaffWithPermissions([]);
        $request = $this->createOrderRequestFor($user);
        $this->actingAs($user);
        $component = app(PosScreen::class);
        $component->request_id = $request->id;
        $request->update(['created_by' => $otherUser->id]);

        try {
            $component->save();
            $this->fail('A former request owner reached the save workflow.');
        } catch (HttpException $exception) {
            $this->assertSame(403, $exception->getStatusCode());
        }

        $this->assertDatabaseHas('order_requests', ['id' => $request->id, 'created_by' => $otherUser->id]);
    }

    private function createOrderRequestFor(User $owner): OrderRequest
    {
        return OrderRequest::create([
            'request_number' => 'REQ-AUTH-'.Str::random(8),
            'created_by' => $owner->id,
            'total_amount' => 10,
            'status' => 0,
            'payload' => [
                'customer_id' => null,
                'order_date' => now()->toDateTimeString(),
                'delivery_date' => now()->addDay()->toDateTimeString(),
                'tax_type' => 1,
                'discount' => 0,
                'note' => null,
                'details' => [],
                'addons' => [],
                'payments' => [],
            ],
        ]);
    }

    private function createStaffWithPermissions(array $permissionNames): User
    {
        $role = UserRole::forceCreate(['name' => 'POS Role '.Str::uuid()]);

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
            'name' => 'POS Staff',
            'email' => Str::uuid().'@example.com',
            'password' => bcrypt('password'),
            'user_type' => 2,
            'role_id' => $role->id,
            'is_active' => 1,
        ]);
    }

    private function createOrderFor(User $owner): Order
    {
        return Order::create([
            'order_number' => 'POS-AUTH-'.Str::random(8),
            'order_date' => now(),
            'delivery_date' => now()->addDay(),
            'total' => 10,
            'status' => 0,
            'created_by' => $owner->id,
        ]);
    }

    private function createCartItem(float $price): array
    {
        $service = Service::create([
            'service_name' => 'Payment Service ' . uniqid(),
            'is_active' => 1,
            'icon' => 'default.png',
        ]);
        $serviceType = ServiceType::create([
            'service_type_name' => 'Payment Type ' . uniqid(),
            'is_active' => 1,
        ]);
        \App\Models\ServiceDetail::create([
            'service_id' => $service->id,
            'service_type_id' => $serviceType->id,
            'service_price' => $price,
        ]);

        return [$service, $serviceType];
    }
}
