<?php

namespace Tests\Feature\Livewire;

use App\Livewire\Settings\Staff\StaffList;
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

class StaffMutationAuthorizationTest extends TestCase
{
    use DatabaseTransactions;

    public function test_user_list_access_does_not_permit_create_toggle_or_delete(): void
    {
        $user = $this->createStaff(['user_list']);
        $target = $this->createStaff([]);

        Livewire::actingAs($user)
            ->test(StaffList::class)
            ->call('save')
            ->assertForbidden();

        Livewire::actingAs($user)
            ->test(StaffList::class)
            ->call('toggle', $target->id)
            ->assertForbidden();

        Livewire::actingAs($user)
            ->test(StaffList::class)
            ->call('delete', $target->id)
            ->assertForbidden();

        $this->assertTrue((bool) $target->fresh()->is_active);
        $this->assertNotSoftDeleted($target);
    }

    public function test_staff_mutations_cannot_target_a_super_admin(): void
    {
        $user = $this->createStaff(['user_list', 'user_edit', 'user_delete']);
        $admin = User::create([
            'name' => 'Protected Admin',
            'email' => Str::uuid().'@example.com',
            'password' => bcrypt('password'),
            'user_type' => 1,
            'is_active' => 1,
        ]);

        foreach (['edit', 'toggle', 'delete'] as $method) {
            try {
                Livewire::actingAs($user)
                    ->test(StaffList::class)
                    ->call($method, $admin->id);

                $this->fail("Staff mutation {$method} resolved a super-admin target.");
            } catch (ModelNotFoundException $exception) {
                $this->assertSame(User::class, $exception->getModel());
            }
        }

        $this->assertNotSoftDeleted($admin);
        $this->assertTrue((bool) $admin->fresh()->is_active);
    }

    public function test_staff_update_rechecks_permission_after_edit(): void
    {
        $user = $this->createStaff(['user_list', 'user_edit']);
        $target = $this->createStaff([]);
        $originalName = $target->name;
        $component = Livewire::actingAs($user)
            ->test(StaffList::class)
            ->call('edit', $target->id)
            ->set('name', 'Unauthorized Rename');

        UserRolePermission::where('role_id', $user->role_id)
            ->where('permission_name', 'user_edit')
            ->delete();

        $component->call('update')->assertForbidden();
        $this->assertSame($originalName, $target->fresh()->name);
    }

    public function test_staff_edit_identity_is_locked(): void
    {
        $user = $this->createStaff(['user_list', 'user_edit']);
        $first = $this->createStaff([]);
        $second = $this->createStaff([]);

        try {
            Livewire::actingAs($user)
                ->test(StaffList::class)
                ->call('edit', $first->id)
                ->set('staff_id', $second->id);

            $this->fail('A locked staff target accepted substitution.');
        } catch (CannotUpdateLockedPropertyException $exception) {
            $this->assertSame('staff_id', $exception->property);
        }
    }

    public function test_forged_visibility_ids_are_filtered_to_existing_staff(): void
    {
        $user = $this->createStaff(['user_list', 'user_create']);
        $visibleStaff = $this->createStaff([]);
        $admin = User::create([
            'name' => 'Excluded Admin',
            'email' => Str::uuid().'@example.com',
            'password' => bcrypt('password'),
            'user_type' => 1,
            'is_active' => 1,
        ]);
        $role = UserRole::forceCreate(['name' => 'Created Staff Role '.Str::uuid()]);

        Livewire::actingAs($user)
            ->test(StaffList::class)
            ->set('name', 'Created Staff')
            ->set('phone', '555-0100')
            ->set('email', Str::uuid().'@example.com')
            ->set('password', 'password')
            ->set('user_role', $role->id)
            ->set('viewable_staff_ids', [$visibleStaff->id, $admin->id, 999999])
            ->set('viewable_staff_customers_ids', [$visibleStaff->id, $admin->id, 999999])
            ->call('save');

        $created = User::where('name', 'Created Staff')->sole();
        $this->assertSame((string) $visibleStaff->id, $created->viewable_staff_orders);
        $this->assertSame((string) $visibleStaff->id, $created->viewable_staff_customers);
    }

    private function createStaff(array $permissionNames): User
    {
        $role = UserRole::forceCreate(['name' => 'Staff Role '.Str::uuid()]);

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
            'name' => 'Staff '.Str::random(8),
            'phone' => '555-'.random_int(1000, 9999),
            'email' => Str::uuid().'@example.com',
            'password' => bcrypt('password'),
            'user_type' => 2,
            'role_id' => $role->id,
            'is_active' => 1,
        ]);
    }
}
