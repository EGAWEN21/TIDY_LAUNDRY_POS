<?php

namespace Tests\Feature\Livewire;

use App\Livewire\Orders\OrderRequestsList;
use App\Models\OrderRequest;
use App\Models\Permission;
use App\Models\User;
use App\Models\UserRole;
use App\Models\UserRolePermission;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Str;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Livewire;
use Tests\TestCase;

class OrderRequestMutationAuthorizationTest extends TestCase
{
    use DatabaseTransactions;

    public function test_request_owner_cannot_delete_another_users_request(): void
    {
        $user = $this->createStaff([]);
        $otherUser = $this->createStaff([]);
        $foreignRequest = $this->createRequest($otherUser);

        Livewire::actingAs($user)
            ->test(OrderRequestsList::class)
            ->call('deleteRequest', $foreignRequest->id)
            ->assertForbidden();

        $this->assertDatabaseHas('order_requests', ['id' => $foreignRequest->id]);
    }

    public function test_elevated_delete_permission_is_rechecked_on_the_request(): void
    {
        $user = $this->createStaff(['delete_order_requests']);
        $otherUser = $this->createStaff([]);
        $foreignRequest = $this->createRequest($otherUser);
        $component = Livewire::actingAs($user)->test(OrderRequestsList::class);

        UserRolePermission::where('role_id', $user->role_id)
            ->where('permission_name', 'delete_order_requests')
            ->delete();

        $component->call('deleteRequest', $foreignRequest->id)->assertForbidden();

        $this->assertDatabaseHas('order_requests', ['id' => $foreignRequest->id]);
    }

    public function test_rejected_request_cannot_be_accepted(): void
    {
        $user = $this->createStaff(['accept_reject_order']);
        $request = $this->createRequest($user, 2);

        Livewire::actingAs($user)
            ->test(OrderRequestsList::class)
            ->call('acceptOrder', $request->id)
            ->assertStatus(409);

        $this->assertDatabaseHas('order_requests', ['id' => $request->id, 'status' => 2]);
        $this->assertDatabaseMissing('orders', ['uuid' => $request->uuid]);
    }

    public function test_rejected_request_cannot_open_the_rejection_workflow(): void
    {
        $user = $this->createStaff(['accept_reject_order']);
        $request = $this->createRequest($user, 2);

        Livewire::actingAs($user)
            ->test(OrderRequestsList::class)
            ->call('rejectModal', $request->id)
            ->assertStatus(409);

        $this->assertDatabaseHas('order_requests', ['id' => $request->id, 'status' => 2]);
    }

    public function test_rejection_target_rejects_wire_level_substitution(): void
    {
        $user = $this->createStaff(['accept_reject_order']);
        $first = $this->createRequest($user);
        $second = $this->createRequest($user);

        try {
            Livewire::actingAs($user)
                ->test(OrderRequestsList::class)
                ->call('rejectModal', $first->id)
                ->set('reject_id', $second->id);

            $this->fail('A locked rejection target accepted a wire-level substitution.');
        } catch (CannotUpdateLockedPropertyException $exception) {
            $this->assertSame('reject_id', $exception->property);
        }

        $this->assertDatabaseHas('order_requests', ['id' => $first->id, 'status' => 0]);
        $this->assertDatabaseHas('order_requests', ['id' => $second->id, 'status' => 0]);
    }

    public function test_rejection_permission_is_rechecked_after_the_modal_opens(): void
    {
        $user = $this->createStaff(['accept_reject_order']);
        $request = $this->createRequest($user);
        $component = Livewire::actingAs($user)
            ->test(OrderRequestsList::class)
            ->call('rejectModal', $request->id)
            ->set('rejection_note', 'No longer authorized');

        UserRolePermission::where('role_id', $user->role_id)
            ->where('permission_name', 'accept_reject_order')
            ->delete();

        $component->call('rejectOrder')->assertForbidden();

        $this->assertDatabaseHas('order_requests', ['id' => $request->id, 'status' => 0]);
    }

    private function createStaff(array $permissionNames): User
    {
        $role = UserRole::forceCreate(['name' => 'Request Role '.Str::uuid()]);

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
            'name' => 'Request Staff',
            'email' => Str::uuid().'@example.com',
            'password' => bcrypt('password'),
            'user_type' => 2,
            'role_id' => $role->id,
            'is_active' => 1,
        ]);
    }

    private function createRequest(User $owner, int $status = 0): OrderRequest
    {
        return OrderRequest::create([
            'request_number' => 'REQ-AUTH-'.Str::random(8),
            'created_by' => $owner->id,
            'total_amount' => 10,
            'status' => $status,
            'uuid' => (string) Str::uuid(),
            'payload' => [
                'order_date' => now()->toDateTimeString(),
                'delivery_date' => now()->addDay()->toDateTimeString(),
                'sub_total' => 10,
                'addon_total' => 0,
                'discount' => 0,
                'tax_percentage' => 0,
                'tax_amount' => 0,
                'tax_type' => 1,
                'taxable_amount' => 10,
                'total' => 10,
                'details' => [],
                'payments' => [],
                'addons' => [],
            ],
        ]);
    }
}
