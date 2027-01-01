<?php

namespace App\Livewire\Settings\Staff;

use Livewire\Component;
use App\Models\User;
use App\Models\Translation;
use App\Models\UserRole;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;

class StaffList extends Component
{
    public $name;
    public $phone;
    public $email;
    public $password;
    public $address;
    public $is_active = 1;
    public $staffs;
    public $staff;
    #[Locked]
    public $staff_id;
    public $search = '';
    public $lang;
    public $is_active_edit = true;
    public $roles;
    public $user_role;
    public $can_view_all_orders = false;
    public $viewable_staff_ids = [];
    public $can_view_all_customers = false;
    public $viewable_staff_customers_ids = [];
    #[Title('Staff')]
    public function render()
    {
        $query = User::where('user_type', 2)->latest();

        if ($this->search != '') {
            $query->where('name', 'like', '%' . sanitize_search($this->search) . '%');
        }
        if (session()->has('selected_language')) {   /*if session has selected language */
            $this->lang = Translation::where('id', session()->get('selected_language'))->first();
        } else {
            /* if session has no selected language */
            $this->lang = Translation::where('default', 1)->first();
        }
        $this->staffs = $query->get();
        return view('livewire.settings.staff.staff-list');
    }

    public function mount()
    {
        if (!\Illuminate\Support\Facades\Gate::allows('user_list')) {
            abort(404);
        }
        $this->roles = UserRole::latest()->get();
        if (count($this->roles) > 0) {
            $this->user_role = $this->roles->first()->id;
        }
    }
    public function resetFields()
    {
        $this->name = '';
        $this->phone = '';
        $this->email = '';
        $this->password = '';
        $this->address = '';
        $this->is_active = 1;
        $this->can_view_all_orders = false;
        $this->viewable_staff_ids = [];
        $this->can_view_all_customers = false;
        $this->viewable_staff_customers_ids = [];
        $this->staff = null;
        $this->staff_id = null;
        if (count($this->roles) > 0) {
            $this->user_role = $this->roles->first()->id;
        }
        $this->resetErrorBag();
    }
    public function save()
    {
        Gate::authorize('user_create');
        $this->validate([
            'name' => 'required',
            'phone' => 'required',
            'user_role' => ['required', Rule::exists('user_roles', 'id')],
            'email' => 'required|email|unique:users,email,NULL,id,deleted_at,NULL',
            'password' => 'required'
        ]);
        $viewable_staff_orders = $this->visibilityValue(
            $this->can_view_all_orders,
            $this->viewable_staff_ids,
        );
        $viewable_staff_customers = $this->visibilityValue(
            $this->can_view_all_customers,
            $this->viewable_staff_customers_ids,
        );

        User::create([
            'name'  => $this->name,
            'phone' => $this->phone,
            'email' => $this->email,
            'password'  => Hash::make($this->password),
            'user_type' => 2,
            'role_id' => $this->user_role,
            'is_active' => $this->is_active ?? 0,
            'viewable_staff_orders' => $viewable_staff_orders,
            'viewable_staff_customers' => $viewable_staff_customers
        ]);
        $this->dispatch('closemodal');
        $this->resetFields();
        $this->dispatch(
            'alert',
            ['type' => 'success',  'message' => 'Staff was created!']
        );
    }

    public function toggle($id)
    {
        Gate::authorize('user_edit');
        $staff = $this->staffQuery()->findOrFail($id);
        if ($staff->is_active == 1) {
            $staff->is_active = 0;
            $staff->revokeAccessArtifacts();
        } elseif ($staff->is_active == 0) {
            $staff->is_active = 1;
        }
        $staff->save();
    }

    public function updatedIsActiveEdit($value)
    {
        // Handle the updated state if needed
        // dd($value);
    }

    public function edit($id)
    {
        Gate::authorize('user_edit');
        $this->resetErrorBag();
        $this->staff = $this->staffQuery()->findOrFail($id);
        $this->staff_id = $this->staff->id;
        $this->name = $this->staff->name;
        $this->email = $this->staff->email;
        $this->phone = $this->staff->phone;
        $this->user_role = $this->staff->role_id ?? count($this->roles) > 0 ? $this->roles->first()->id : null;
        $this->is_active_edit = $this->staff->is_active == 1 ? true : false;

        $this->can_view_all_orders = $this->staff->viewable_staff_orders === 'all';
        $this->viewable_staff_ids = ($this->staff->viewable_staff_orders && $this->staff->viewable_staff_orders !== 'all')
            ? explode(',', $this->staff->viewable_staff_orders)
            : [];

        $this->can_view_all_customers = $this->staff->viewable_staff_customers === 'all';
        $this->viewable_staff_customers_ids = ($this->staff->viewable_staff_customers && $this->staff->viewable_staff_customers !== 'all')
            ? explode(',', $this->staff->viewable_staff_customers)
            : [];
    }

    public function update()
    {
        Gate::authorize('user_edit');
        $staff = $this->staffQuery()->findOrFail($this->staff_id);
        $this->validate([
            'name' => 'required',
            'user_role' => ['required', Rule::exists('user_roles', 'id')],
            'phone' => 'required',
            'email' => 'required|email|unique:users,email,' . $staff->id . ',id,deleted_at,NULL',
        ]);
        $staff->name = $this->name;
        $staff->email = $this->email;
        $staff->phone = $this->phone;
        $staff->role_id = $this->user_role;
        $staff->is_active = $this->is_active_edit ?? 0;
        if ($staff->is_active == 0) {
            $staff->revokeAccessArtifacts();
        }

        $staff->viewable_staff_orders = $this->visibilityValue(
            $this->can_view_all_orders,
            $this->viewable_staff_ids,
            $staff->id,
        );
        $staff->viewable_staff_customers = $this->visibilityValue(
            $this->can_view_all_customers,
            $this->viewable_staff_customers_ids,
            $staff->id,
        );

        if ($this->password != '') {
            $staff->password = Hash::make($this->password);
        }
        $staff->save();
        $this->resetFields();
        $this->dispatch('closemodal');
        $this->dispatch(
            'alert',
            ['type' => 'success',  'message' => 'Staff was updated!']
        );
    }

    public function delete($id)
    {
        Gate::authorize('user_delete');
        $staff = $this->staffQuery()->findOrFail($id);

        $staff->revokeAccessArtifacts();
        $staff->delete(); // Soft Delete
        $this->dispatch('alert', ['type' => 'success', 'message' => 'Staff moved to Recycle Bin!']);
    }

    private function staffQuery()
    {
        return User::query()->where('user_type', 2);
    }

    private function visibilityValue(bool $viewAll, array $submittedIds, ?int $excludedId = null): ?string
    {
        if ($viewAll) {
            return 'all';
        }

        $query = $this->staffQuery()->whereIn('id', array_unique(array_map('intval', $submittedIds)));
        if ($excludedId !== null) {
            $query->whereKeyNot($excludedId);
        }

        $ids = $query->orderBy('id')->pluck('id')->all();

        return $ids === [] ? null : implode(',', $ids);
    }

}
