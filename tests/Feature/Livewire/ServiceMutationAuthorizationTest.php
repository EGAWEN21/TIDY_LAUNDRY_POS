<?php


namespace Tests\Feature\Livewire;

use App\Livewire\Service\ServiceAddonsList;
use App\Livewire\Service\ServiceEdit;
use App\Livewire\Service\ServiceList;
use App\Livewire\Service\ServiceManage;
use App\Livewire\Service\ServiceTypesList;
use App\Models\Addon;
use App\Models\Permission;
use App\Models\Service;
use App\Models\ServiceDetail;
use App\Models\ServiceType;
use App\Models\User;
use App\Models\UserRole;
use App\Models\UserRolePermission;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Str;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Livewire;
use Tests\TestCase;

class ServiceMutationAuthorizationTest extends TestCase
{
    use DatabaseTransactions;

    public function test_list_permissions_do_not_permit_catalog_mutations(): void
    {
        $user = $this->createStaff(['service_list', 'service_type_list', 'addon_list']);
        $service = $this->createService();

        Livewire::actingAs($user)
            ->test(ServiceList::class)
            ->call('delete', $service->id)
            ->assertForbidden();

        Livewire::actingAs($user)
            ->test(ServiceTypesList::class)
            ->call('create')
            ->assertForbidden();

        Livewire::actingAs($user)
            ->test(ServiceAddonsList::class)
            ->call('create')
            ->assertForbidden();

        $this->assertDatabaseHas('services', ['id' => $service->id]);
    }

    public function test_addon_update_rechecks_permission_and_locks_its_target(): void
    {
        $user = $this->createStaff(['addon_list', 'addon_edit']);
        $first = Addon::create(['addon_name' => 'First Addon', 'addon_price' => 10, 'is_active' => 1]);
        $second = Addon::create(['addon_name' => 'Second Addon', 'addon_price' => 20, 'is_active' => 1]);
        $component = Livewire::actingAs($user)
            ->test(ServiceAddonsList::class)
            ->call('edit', $first->id)
            ->set('name', 'Unauthorized Rename');

        try {
            Livewire::actingAs($user)
                ->test(ServiceAddonsList::class)
                ->call('edit', $first->id)
                ->set('addon_id', $second->id);

            $this->fail('A locked addon target accepted substitution.');
        } catch (CannotUpdateLockedPropertyException $exception) {
            $this->assertSame('addon_id', $exception->property);
        }

        $this->removePermission($user, 'addon_edit');
        $component->call('update')->assertForbidden();
        $this->assertSame('First Addon', $first->fresh()->addon_name);
    }

    public function test_service_type_reorder_rechecks_permission_and_prevalidates_all_ids(): void
    {
        $user = $this->createStaff(['service_type_list', 'service_type_edit']);
        $first = ServiceType::create(['service_type_name' => 'First Type', 'is_active' => 1, 'position' => 5]);
        $second = ServiceType::create(['service_type_name' => 'Second Type', 'is_active' => 1, 'position' => 6]);

        Livewire::actingAs($user)
            ->test(ServiceTypesList::class)
            ->call('updateOrder', [$second->id, 999999, $first->id])
            ->assertNotFound();

        $this->assertSame(5, $first->fresh()->position);
        $this->assertSame(6, $second->fresh()->position);

        $component = Livewire::actingAs($user)->test(ServiceTypesList::class);
        $this->removePermission($user, 'service_type_edit');
        $component->call('updateOrder', [$second->id, $first->id])->assertForbidden();
    }

    public function test_service_edit_rechecks_permission_and_locks_its_target(): void
    {
        $user = $this->createStaff(['service_edit']);
        $type = ServiceType::create(['service_type_name' => 'Edit Type', 'is_active' => 1]);
        $first = $this->createService($type);
        $second = $this->createService($type);
        $component = Livewire::actingAs($user)
            ->test(ServiceEdit::class, ['id' => $first->id])
            ->set('service_name', 'Unauthorized Rename');

        try {
            Livewire::actingAs($user)
                ->test(ServiceEdit::class, ['id' => $first->id])
                ->set('service_id', $second->id);

            $this->fail('A locked service target accepted substitution.');
        } catch (CannotUpdateLockedPropertyException $exception) {
            $this->assertSame('service_id', $exception->property);
        }

        $this->removePermission($user, 'service_edit');
        $component->call('save')->assertForbidden();
        $this->assertNotSame('Unauthorized Rename', $first->fresh()->service_name);
    }

    public function test_icon_deletion_rejects_path_traversal(): void
    {
        $user = $this->createStaff(['service_create']);

        Livewire::actingAs($user)
            ->test(ServiceManage::class)
            ->call('deleteIcon', '../logo-192.png')
            ->assertStatus(422);
    }

    private function createStaff(array $permissionNames): User
    {
        $role = UserRole::forceCreate(['name' => 'Service Role '.Str::uuid()]);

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
            'name' => 'Service Staff',
            'email' => Str::uuid().'@example.com',
            'password' => bcrypt('password'),
            'user_type' => 2,
            'role_id' => $role->id,
            'is_active' => 1,
        ]);
    }

    private function removePermission(User $user, string $permissionName): void
    {
        UserRolePermission::where('role_id', $user->role_id)
            ->where('permission_name', $permissionName)
            ->delete();
    }

    private function createService(?ServiceType $type = null): Service
    {
        $service = Service::create([
            'service_name' => 'Service '.Str::random(8),
            'icon' => 'lucide:shirt',
            'is_active' => 1,
        ]);

        if ($type) {
            ServiceDetail::create([
                'service_id' => $service->id,
                'service_type_id' => $type->id,
                'service_price' => 25,
            ]);
        }

        return $service;
    }
}
