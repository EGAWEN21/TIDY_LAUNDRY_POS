<?php

namespace Tests\Feature\Api;

use Tests\TestCase;
use App\Models\User;
use App\Models\Service;
use App\Models\ServiceType;
use App\Models\ServiceDetail;
use App\Models\UserRole;
use App\Models\OrderRequest;
use App\Models\Permission;
use App\Models\UserRolePermission;
use Illuminate\Foundation\Testing\DatabaseTransactions;

class SyncOfflineOrdersApiTest extends TestCase
{
    use DatabaseTransactions;

    public function test_it_secures_the_sync_orders_api_endpoint(): void
    {
        $response = $this->postJson('/api/pos/sync-orders', [
            'orders' => []
        ]);

        $response->assertStatus(401);
    }

    public function test_it_successfully_syncs_a_valid_offline_order(): void
    {
        $user = User::create([
            'name' => 'API User',
            'email' => 'api@example.com',
            'password' => bcrypt('password'),
            'user_type' => 1,
            'is_active' => 1,
        ]);

        $service = Service::create([
            'service_name' => 'Wash',
            'is_active' => 1,
            'icon' => 'default.png'
        ]);

        $serviceType = ServiceType::create([
            'service_type_name' => 'Standard',
            'is_active' => 1
        ]);

        $payload = [
            'orders' => [
                [
                    'uuid' => 'dummy-uuid-1234',
                    'new_customer' => [
                        'name' => 'Offline Jane',
                        'phone' => '0987654321',
                        'uuid' => 'customer-uuid-123'
                    ],
                    'order_date' => now()->toDateString(),
                    'delivery_date' => now()->addDays(2)->toDateString(),
                    'sub_total' => 100.0,
                    'addon_total' => 0.0,
                    'discount' => 0.0,
                    'tax_percentage' => 0.0,
                    'tax_amount' => 0.0,
                    'tax_type' => 1,
                    'taxable_amount' => 100.0,
                    'total' => 100.0,
                    'note' => 'Offline test',
                    'status' => 0,
                    'details' => [
                        [
                            'service_id' => $service->id,
                            'service_name' => $serviceType->service_type_name,
                            'service_quantity' => 1,
                            'service_price' => 100.0,
                            'service_detail_total' => 100.0,
                        ]
                    ],
                    'addons' => [],
                    'payments' => []
                ]
            ]
        ];

        $token = $user->createToken('pos-token')->plainTextToken;

        $response = $this->withHeaders([
            'Authorization' => 'Bearer ' . $token,
        ])->postJson('/api/pos/sync-orders', $payload);

        $response->assertStatus(200);
        $response->assertJsonStructure([
            'synced_orders',
            'requires_approval',
            'failed'
        ]);

        $json = $response->json();

        // Assert that the customer was created
        $this->assertDatabaseHas('customers', [
            'phone' => '0987654321',
            'name' => 'Offline Jane'
        ]);

        // Since it's a Super Admin (user_type = 1), it should bypass approval and create the order directly
        $this->assertArrayHasKey('dummy-uuid-1234', $json['requires_approval']);
        $this->assertFalse($json['requires_approval']['dummy-uuid-1234']);

        $this->assertDatabaseHas('orders', [
            'uuid' => 'dummy-uuid-1234'
        ]);
    }

    public function test_it_creates_a_numbered_request_when_staff_requires_approval(): void
    {
        $role = UserRole::forceCreate(['name' => 'Cashier']);
        $this->grantPermissions($role, ['order_create', 'customer_create']);
        $user = User::create([
            'name' => 'Cashier',
            'email' => 'cashier@example.com',
            'password' => bcrypt('password'),
            'user_type' => 2,
            'role_id' => $role->id,
            'is_active' => 1,
        ]);
        $service = Service::create([
            'service_name' => 'Wash',
            'is_active' => 1,
            'icon' => 'default.png',
        ]);
        $serviceType = ServiceType::create([
            'service_type_name' => 'Standard',
            'is_active' => 1,
        ]);
        ServiceDetail::create([
            'service_id' => $service->id,
            'service_type_id' => $serviceType->id,
            'service_price' => 25,
        ]);
        $uuid = 'approval-required-order';
        $token = $user->createToken('pos-token')->plainTextToken;

        $response = $this->withToken($token)->postJson('/api/pos/sync-orders', [
            'orders' => [[
                'uuid' => $uuid,
                'new_customer' => [
                    'name' => 'Offline Customer',
                    'phone' => '5551000',
                    'uuid' => 'offline-customer-uuid',
                ],
                'order_date' => now()->toDateString(),
                'delivery_date' => now()->addDay()->toDateString(),
                'sub_total' => 25,
                'addon_total' => 0,
                'discount' => 0,
                'tax_percentage' => 0,
                'tax_amount' => 0,
                'tax_type' => 1,
                'taxable_amount' => 25,
                'total' => 25,
                'status' => 0,
                'details' => [[
                    'service_id' => $service->id,
                    'service_name' => $serviceType->service_type_name,
                    'service_quantity' => 1,
                    'service_price' => 25,
                    'service_detail_total' => 25,
                ]],
                'addons' => [],
                'payments' => [],
            ]],
        ]);

        $response->assertOk()
            ->assertJsonPath("requires_approval.{$uuid}", true)
            ->assertJsonPath('failed', []);
        $this->assertDatabaseHas('order_requests', [
            'uuid' => $uuid,
            'request_number' => 'REQ-0001',
            'status' => 0,
        ]);
    }

    public function test_embedded_customer_creation_requires_customer_create_permission(): void
    {
        $role = UserRole::forceCreate(['name' => 'Restricted Cashier']);
        $this->grantPermissions($role, ['order_create']);
        $user = User::create([
            'name' => 'Restricted Cashier',
            'email' => 'restricted-cashier@example.com',
            'password' => bcrypt('password'),
            'user_type' => 2,
            'role_id' => $role->id,
            'is_active' => 1,
        ]);
        $uuid = 'unauthorized-customer-order';
        $customerUuid = 'unauthorized-customer-uuid';

        $this->withToken($user->createToken('pos-token')->plainTextToken)
            ->postJson('/api/pos/sync-orders', [
                'orders' => [[
                    'uuid' => $uuid,
                    'new_customer' => [
                        'uuid' => $customerUuid,
                        'name' => 'Unauthorized Customer',
                        'phone' => '5552000',
                    ],
                ]],
            ])
            ->assertOk()
            ->assertJsonPath(
                "failed.{$uuid}",
                'Validation/Sync Error: Missing customer_create permission.',
            );

        $this->assertDatabaseMissing('customers', ['uuid' => $customerUuid]);
        $this->assertDatabaseMissing('orders', ['uuid' => $uuid]);
        $this->assertDatabaseMissing('order_requests', ['uuid' => $uuid]);
    }

    public function test_another_users_request_uuid_cannot_resubmit_a_rejected_request(): void
    {
        $ownerRole = UserRole::forceCreate(['name' => 'Rejected Request Owner Role']);
        $attackerRole = UserRole::forceCreate(['name' => 'Rejected Request Attacker Role']);
        $this->grantPermissions($ownerRole, ['order_create']);
        $this->grantPermissions($attackerRole, ['order_create']);

        $owner = User::create([
            'name' => 'Rejected Request Owner',
            'email' => 'request-owner@example.com',
            'password' => bcrypt('password'),
            'user_type' => 2,
            'role_id' => $ownerRole->id,
            'is_active' => 1,
        ]);
        $attacker = User::create([
            'name' => 'Rejected Request Attacker',
            'email' => 'request-attacker@example.com',
            'password' => bcrypt('password'),
            'user_type' => 2,
            'role_id' => $attackerRole->id,
            'is_active' => 1,
        ]);
        $uuid = 'foreign-rejected-request-uuid';
        $request = OrderRequest::create([
            'request_number' => 'REQ-FOREIGN',
            'created_by' => $owner->id,
            'total_amount' => 10,
            'payload' => ['note' => 'Owner payload'],
            'status' => 2,
            'rejection_reason' => 'Owner must correct this request',
            'rejection_note' => 'Owner must correct this request',
            'uuid' => $uuid,
        ]);

        $this->withToken($attacker->createToken('pos-token')->plainTextToken)
            ->postJson('/api/pos/sync-orders', [
                'orders' => [[
                    'uuid' => $uuid,
                ]],
            ])
            ->assertOk()
            ->assertJsonPath(
                "failed.{$uuid}",
                'Validation/Sync Error: This order UUID belongs to another user.',
            )
            ->assertJsonMissingPath("synced_orders.{$uuid}");

        $request->refresh();
        $this->assertSame($owner->id, $request->created_by);
        $this->assertSame(2, $request->status);
        $this->assertSame('Owner must correct this request', $request->rejection_reason);
        $this->assertSame(['note' => 'Owner payload'], $request->payload);
    }

    public function test_it_returns_rejected_requests_with_the_canonical_reason(): void
    {
        $role = UserRole::forceCreate(['name' => 'Rejected Request Cashier']);
        $this->grantPermissions($role, ['order_create']);
        $user = User::create([
            'name' => 'Rejected Request Owner',
            'email' => 'rejected-owner@example.com',
            'password' => bcrypt('password'),
            'user_type' => 2,
            'role_id' => $role->id,
            'is_active' => 1,
        ]);
        OrderRequest::create([
            'request_number' => 'REQ-REJECTED',
            'created_by' => $user->id,
            'total_amount' => 10,
            'payload' => [],
            'status' => 2,
            'rejection_reason' => 'Correct the customer details',
            'rejection_note' => 'Correct the customer details',
            'uuid' => 'rejected-request-uuid',
        ]);
        $token = $user->createToken('pos-token')->plainTextToken;

        $this->withToken($token)
            ->getJson('/api/pos/rejected-orders')
            ->assertOk()
            ->assertJsonPath('data.rejected_orders.0.uuid', 'rejected-request-uuid')
            ->assertJsonPath('data.rejected_orders.0.rejection_reason', 'Correct the customer details');
    }

    private function grantPermissions(UserRole $role, array $permissionNames): void
    {
        foreach ($permissionNames as $permissionName) {
            $permission = Permission::where('name', $permissionName)->firstOrFail();

            UserRolePermission::forceCreate([
                'name' => $permission->name,
                'permission_name' => $permission->name,
                'role_id' => $role->id,
                'permission_id' => $permission->id,
            ]);
        }
    }
}
