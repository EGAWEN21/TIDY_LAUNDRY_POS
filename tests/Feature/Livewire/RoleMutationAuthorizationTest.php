<?php

namespace Tests\Feature\Livewire;

use App\Livewire\Roles\RolesList;
use App\Models\Permission;
use App\Models\User;
use App\Models\UserRole;
use App\Models\UserRolePermission;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Str;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Livewire;
use Tests\TestCase;

class RoleMutationAuthorizationTest extends TestCase
{
    use DatabaseTransactions;

    public function test_role_list_access_does_not_permit_create_or_delete(): void
    {
        $user = $this->createStaff(['role_list']);
        $target = UserRole::forceCreate(['name' => 'Protected Role '.Str::uuid()]);

        Livewire::actingAs($user)
            ->test(RolesList::class)
            ->set('name', 'Unauthorized Role')
            ->call('create')
            ->assertForbidden();

        Livewire::actingAs($user)
            ->test(RolesList::class)
            ->call('delete', $target->id)
            ->assertForbidden();

        $this->assertDatabaseMissing('user_roles', ['name' => 'Unauthorized Role']);
        $this->assertDatabaseHas('user_roles', ['id' => $target->id]);
    }

    public function test_role_update_rechecks_permission_after_edit(): void
    {
        $user = $this->createStaff(['role_list', 'role_edit']);
        $target = UserRole::forceCreate(['name' => 'Original Role '.Str::uuid()]);
        $component = Livewire::actingAs($user)
            ->test(RolesList::class)
            ->call('edit', $target->id)
            ->set('name', 'Unauthorized Rename');

        UserRolePermission::where('role_id', $user->role_id)
            ->where('permission_name', 'role_edit')
            ->delete();

        $component->call('update')->assertForbidden();
        $this->assertSame($target->name, $target->fresh()->name);
    }

    public function test_role_edit_identity_is_locked(): void
    {
        $user = $this->createStaff(['role_list', 'role_edit']);
        $first = UserRole::forceCreate(['name' => 'First Role '.Str::uuid()]);
        $second = UserRole::forceCreate(['name' => 'Second Role '.Str::uuid()]);

        try {
            Livewire::actingAs($user)
                ->test(RolesList::class)
                ->call('edit', $first->id)
                ->set('edit_role_id', $second->id);

            $this->fail('A locked role target accepted substitution.');
        } catch (CannotUpdateLockedPropertyException $exception) {
            $this->assertSame('edit_role_id', $exception->property);
        }
    }

    public function test_unknown_permission_keys_are_not_persisted(): void
    {
        $user = $this->createStaff(['role_list', 'role_create']);

        Livewire::actingAs($user)
            ->test(RolesList::class)
            ->set('name', 'Filtered Role')
            ->set('selected_permissions', [
                'order_list' => true,
                'invented_permission' => true,
            ])
            ->call('create');

        $role = UserRole::where('name', 'Filtered Role')->sole();
        $this->assertDatabaseHas('user_role_permissions', [
            'role_id' => $role->id,
            'permission_name' => 'order_list',
        ]);
        $this->assertDatabaseMissing('user_role_permissions', [
            'role_id' => $role->id,
            'permission_name' => 'invented_permission',
        ]);
    }

    private function createStaff(array $permissionNames): User
    {
        $role = UserRole::forceCreate(['name' => 'Role Admin '.Str::uuid()]);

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
            'name' => 'Role Staff',
            'email' => Str::uuid().'@example.com',
            'password' => bcrypt('password'),
            'user_type' => 2,
            'role_id' => $role->id,
            'is_active' => 1,
        ]);
    }
}
