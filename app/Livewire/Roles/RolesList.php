<?php

namespace App\Livewire\Roles;

use App\Models\Permission;
use Livewire\Component;
use App\Models\Translation;
use App\Models\UserRole;
use App\Models\UserRolePermission;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;

class RolesList extends Component
{
    public $requiredItems = [
        'Order' => ['order_list'],
        'Customer' => ['customer_list'],
        'Service' => ['service_list'],
        'Addon' => ['addon_list'],
        'Expense' => ['expense_list'],
        'Payment' => ['payment_list'],
        'Setting' => ['setting_view'],
        'User' => ['user_list'],
        'Role' => ['role_list'],
        'Report' => null,
        'Translation' => ['translation_list'],
        'Service Type' => ['service_type_list'],
        'Expense Category' => ['expense_category_list'],
        'Order Approval' => ['accept_reject_order', 'bypass_order_approval', 'view_all_requests', 'edit_pending_requests', 'delete_order_requests', 'bypass_approval_under_limit'],
        'Bulk Actions' => null,
    ];

    public $roles;
    public $role;
    public $editRole;
    #[Locked]
    public $edit_role_id;
    public $search_query;
    public $lang ;
    public $permissions;
    public $selected_permissions = [];
    public $name;
    #[Title('Roles')]
    public function render()
    {
        $roles = UserRole::latest();
        if ($this->search_query != '') {
            $roles->where('name', 'like', '%' . sanitize_search($this->search_query) . '%');
        }
        $this->roles = $roles->get();
        return view('livewire.roles.roles-list');
    }

    /* process before render */
    public function mount()
    {
        if (!\Illuminate\Support\Facades\Gate::allows('role_list')) {
            abort(404);
        }
        if (session()->has('selected_language')) {  /*if session has selected language */
            $this->lang = Translation::where('id', session()->get('selected_language'))->first();
        } else {
            /* if session has no selected language */
            $this->lang = Translation::where('default', 1)->first();
        }
        //get permissions and order by category
        $permissions = Permission::get();
        $finalPermissions = [];
        foreach ($permissions as $permission) {
            if (!isset($finalPermissions[$permission->category])) {
                $finalPermissions[$permission['category']] = [];
            }
            array_push($finalPermissions[$permission['category']], $permission->toArray());
            $this->selected_permissions[$permission->name] = true;
        }
        $this->permissions = $finalPermissions;
    }

    /* create user role */
    public function create()
    {
        Gate::authorize('role_create');
        $this->validate([
            'name' => 'required',
        ]);

        $userRole = new UserRole();
        $userRole->name = $this->name;
        $userRole->save();

        $this->syncRolePermissions($userRole);
        $this->dispatch('alert', [
            'type' => 'success',
            'message' => 'Role created successfully!'
        ]);
        Cache::forget('permissions');
        $this->dispatch('closemodal');
    }

    /* set the content for edit */
    public function edit($id)
    {
        Gate::authorize('role_edit');
        $this->editRole = UserRole::findOrFail($id);
        $this->edit_role_id = $this->editRole->id;
        $permissions = UserRolePermission::where('role_id', $this->edit_role_id)->get();
        $this->selected_permissions = [];
        foreach ($permissions as $permission) {
            $this->selected_permissions[$permission->permission_name] = true;
        }
        $this->name = $this->editRole->name;
        $this->resetErrorBag();
    }
    /* update user role */
    public function update()
    {
        Gate::authorize('role_edit');
        $this->validate([
            'name' => 'required',
        ]);

        DB::transaction(function (): void {
            $role = UserRole::query()->lockForUpdate()->findOrFail($this->edit_role_id);
            $role->name = $this->name;
            $role->save();

            UserRolePermission::whereRoleId($role->id)->delete();
            $this->syncRolePermissions($role);
            $this->editRole = $role;
        });
        $this->dispatch('alert', [
            'type' => 'success',
            'message' => 'Role updated successfully!'
        ]);
        Cache::forget('permissions');
        $this->dispatch('closemodal');
    }


    /* process while change the content*/
    public function updated($name, $value)
    {
        if ($name === 'selected_permissions.bypass_order_approval' && $value === true) {
            $this->selected_permissions['bypass_approval_under_limit'] = true;
        }
    }
    /* reset input fields */
    public function resetFields()
    {
        $this->resetErrorBag();
        $this->name = '';
        $this->editRole = null;
        $this->edit_role_id = null;
        $permissions = Permission::get();
        foreach ($permissions as $permission) {
            $this->selected_permissions[$permission->name] = true;
        }
    }

    //delete role
    public function delete($id)
    {
        Gate::authorize('role_delete');
        $role = UserRole::findOrFail($id);
        DB::transaction(function () use ($role): void {
            $role->delete();
            UserRolePermission::where('role_id', $role->id)->delete();
        });
        $this->dispatch('alert', [
            'type' => 'success',
            'message' => 'Role deleted successfully!'
        ]);
        Cache::forget('permissions');
    }

    private function syncRolePermissions(UserRole $role): void
    {
        $selectedNames = collect($this->selected_permissions)
            ->filter(fn ($selected) => $selected === true)
            ->keys();

        Permission::query()
            ->whereIn('name', $selectedNames)
            ->get()
            ->each(function (Permission $permission) use ($role): void {
                $rolePermission = new UserRolePermission();
                $rolePermission->role_id = $role->id;
                $rolePermission->permission_id = $permission->id;
                $rolePermission->permission_name = $permission->name;
                $rolePermission->name = $role->name;
                $rolePermission->save();
            });
    }

    //handle checkbox change
    public function handleCheckChange($categoryName, $permissionName, $targetValue)
    {
        if ($targetValue == false) {
            $currentCategoryPermissions = $this->permissions[$categoryName];
            foreach ($currentCategoryPermissions as $categoryPermission) {
                if (isset($this->selected_permissions[$categoryPermission['name']])) {
                    $this->selected_permissions[$categoryPermission['name']] = false;
                }
            }
        }
    }
}
