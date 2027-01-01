<?php

namespace Tests\Feature\Livewire;

use App\Livewire\Orders\ViewOrderRequest;
use App\Models\Order;
use App\Models\OrderRequest;
use App\Models\Permission;
use App\Models\User;
use App\Models\UserRole;
use App\Models\UserRolePermission;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Tests\TestCase;

class SensitiveReadAuthorizationTest extends TestCase
{
    use DatabaseTransactions;

    public function test_staff_cannot_read_another_users_order_request_without_elevated_authority(): void
    {
        $user = $this->createStaff([]);
        $owner = $this->createStaff([]);
        $request = $this->createRequest($owner);

        Livewire::actingAs($user)
            ->test(ViewOrderRequest::class, ['id' => $request->id])
            ->assertNotFound();
    }

    public function test_owner_and_elevated_staff_can_read_an_order_request(): void
    {
        $owner = $this->createStaff([]);
        $request = $this->createRequest($owner);

        Livewire::actingAs($owner)
            ->test(ViewOrderRequest::class, ['id' => $request->id])
            ->assertOk();

        $viewer = $this->createStaff(['view_all_requests']);
        Livewire::actingAs($viewer)
            ->test(ViewOrderRequest::class, ['id' => $request->id])
            ->assertOk();
    }

    public function test_order_print_permission_cannot_read_an_order_outside_staff_visibility(): void
    {
        $printer = $this->createStaff(['order_print']);
        $owner = $this->createStaff([]);
        $hiddenOrder = $this->createOrder($owner);

        $this->actingAs($printer)
            ->get(route('receipt.view', ['uuid' => $hiddenOrder->id]))
            ->assertNotFound();
    }

    public function test_order_print_permission_can_read_a_visible_order(): void
    {
        $printer = $this->createStaff(['order_print']);
        $order = $this->createOrder($printer);

        $this->actingAs($printer)
            ->get(route('receipt.view', ['uuid' => $order->id]))
            ->assertOk();
    }

    public function test_exact_signed_receipt_is_public_but_identifier_tampering_is_rejected(): void
    {
        $owner = $this->createStaff([]);
        $order = $this->createOrder($owner);
        $otherOrder = $this->createOrder($owner);
        $signedUrl = URL::signedRoute('receipt.view', ['uuid' => $order->id]);

        $this->get($signedUrl)->assertOk();

        $tamperedUrl = str_replace('/receipt/'.$order->id, '/receipt/'.$otherOrder->id, $signedUrl);
        $this->get($tamperedUrl)->assertNotFound();
    }

    private function createStaff(array $permissionNames): User
    {
        $role = UserRole::forceCreate(['name' => 'Read Role '.Str::uuid()]);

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
            'name' => 'Read Staff',
            'email' => Str::uuid().'@example.com',
            'password' => bcrypt('password'),
            'user_type' => 2,
            'role_id' => $role->id,
            'is_active' => 1,
        ]);
    }

    private function createRequest(User $owner): OrderRequest
    {
        return OrderRequest::create([
            'request_number' => 'REQ-READ-'.Str::random(8),
            'created_by' => $owner->id,
            'total_amount' => 10,
            'status' => 0,
            'uuid' => (string) Str::uuid(),
            'payload' => [
                'total' => 10,
                'details' => [],
                'payments' => [],
                'addons' => [],
            ],
        ]);
    }

    private function createOrder(User $owner): Order
    {
        return Order::create([
            'order_number' => 'READ-'.Str::random(10),
            'order_date' => now(),
            'delivery_date' => now()->addDay(),
            'total' => 100,
            'status' => 0,
            'created_by' => $owner->id,
            'uuid' => (string) Str::uuid(),
        ]);
    }
}
