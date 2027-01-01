<?php

namespace App\Livewire\Settings;

use Livewire\Component;
use App\Models\Order;
use App\Models\Payment;
use App\Models\OrderDetail;
use App\Models\OrderAddonDetail;
use App\Models\Customer;
use App\Models\User;
use App\Models\Translation;
use Livewire\Attributes\Title;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\DB;

class RecycleBin extends Component
{
    public $orders;
    public $customers;
    public $staff;
    public $search_query;
    public $selectedItems = [];
    public $lang;
    public $currentTab = 'orders';

    #[Title('Recycle Bin')]
    public function render()
    {
        return view('livewire.settings.recycle-bin');
    }

    public function mount()
    {
        $canOrders = Gate::allows('order_restore') || Gate::allows('order_force_delete');
        $canCustomers = Gate::allows('customer_restore') || Gate::allows('customer_force_delete');
        $canStaff = Gate::allows('user_restore') || Gate::allows('user_force_delete');

        if (!$canOrders && !$canCustomers && !$canStaff) {
            abort(404);
        }

        if ($canOrders) {
            $this->currentTab = 'orders';
        } elseif ($canCustomers) {
            $this->currentTab = 'customers';
        } else {
            $this->currentTab = 'staff';
        }

        if (session()->has('selected_language')) {
            $this->lang = Translation::where('id', session()->get('selected_language'))->first();
        } else {
            $this->lang = Translation::where('default', 1)->first();
        }

        $this->loadData();
    }

    public function switchTab($tab)
    {
        abort_unless(in_array($tab, ['orders', 'customers', 'staff'], true), 404);
        $this->authorizeTab($tab);

        $this->currentTab = $tab;
        $this->selectedItems = [];
        $this->search_query = '';
        $this->loadData();
    }

    public function loadData()
    {
        $this->authorizeTab($this->currentTab);

        if ($this->currentTab == 'orders') {
            $this->loadTrashedOrders();
        } elseif ($this->currentTab == 'customers') {
            $this->loadTrashedCustomers();
        } elseif ($this->currentTab == 'staff') {
            $this->loadTrashedStaff();
        } else {
            abort(404);
        }
    }

    private function authorizeTab(string $tab): void
    {
        $authorized = match ($tab) {
            'orders' => Gate::allows('order_restore') || Gate::allows('order_force_delete'),
            'customers' => Gate::allows('customer_restore') || Gate::allows('customer_force_delete'),
            'staff' => Gate::allows('user_restore') || Gate::allows('user_force_delete'),
            default => false,
        };

        abort_unless($authorized, 403);
    }

    private function getViewableTrashedOrderQuery()
    {
        $query = Order::onlyTrashed();

        if (Auth::user()->user_type != 1 && Auth::user()->viewable_staff_orders !== 'all') {
            $viewableIds = [Auth::id()];
            if (!empty(Auth::user()->viewable_staff_orders)) {
                $viewableIds = array_merge($viewableIds, explode(',', Auth::user()->viewable_staff_orders));
            }
            $query->whereIn('created_by', $viewableIds);
        }

        return $query;
    }

    private function getSelectedViewableTrashedOrders()
    {
        return $this->getSelectedTrashedModels($this->getViewableTrashedOrderQuery());
    }

    private function getViewableTrashedCustomerQuery()
    {
        $query = Customer::onlyTrashed();
        $viewableIds = Auth::user()->getViewableCustomerUserIds();

        if ($viewableIds !== 'all') {
            $query->whereIn('created_by', $viewableIds);
        }

        return $query;
    }

    private function getTrashedStaffQuery()
    {
        return User::onlyTrashed()->where('user_type', 2);
    }

    private function getSelectedTrashedModels($query)
    {
        $ids = array_values(array_unique(array_map('intval', $this->selectedItems)));
        $models = $query->whereIn('id', $ids)->get();
        abort_if($models->count() !== count($ids), 404);

        return $models;
    }

    public function loadTrashedOrders()
    {
        $query = $this->getViewableTrashedOrderQuery()
            ->with('details', 'addons', 'deletedBy')
            ->orderBy('deleted_at', 'DESC');

        if ($this->search_query) {
            $searchQuery = $this->search_query;
            $query->where(function ($q) use ($searchQuery) {
                $q->where('order_number', 'like', '%' . sanitize_search($searchQuery) . '%')
                  ->orWhere('customer_name', 'like', '%' . sanitize_search($searchQuery) . '%')
                  ->orWhere('phone_number', 'like', '%' . sanitize_search($searchQuery) . '%');
            });
        }

        $this->orders = $query->get()->map(function ($order) {
            $order->days_remaining = 90 - now()->diffInDays($order->deleted_at);
            $order->paid_amount = Payment::withTrashed()->where('order_id', $order->id)->sum('received_amount');
            return $order;
        });
    }

    public function loadTrashedCustomers()
    {
        $query = $this->getViewableTrashedCustomerQuery()->orderBy('deleted_at', 'DESC');
        if ($this->search_query) {
            $searchQuery = sanitize_search($this->search_query);
            $query->where(function ($customerQuery) use ($searchQuery) {
                $customerQuery->where('name', 'like', '%' . $searchQuery . '%')
                    ->orWhere('phone', 'like', '%' . $searchQuery . '%');
            });
        }
        $this->customers = $query->get()->map(function ($c) {
            $c->days_remaining = 90 - now()->diffInDays($c->deleted_at);
            return $c;
        });
    }

    public function loadTrashedStaff()
    {
        $query = $this->getTrashedStaffQuery()->with('role')->orderBy('deleted_at', 'DESC');
        if ($this->search_query) {
            $searchQuery = sanitize_search($this->search_query);
            $query->where(function ($staffQuery) use ($searchQuery) {
                $staffQuery->where('name', 'like', '%' . $searchQuery . '%')
                    ->orWhere('email', 'like', '%' . $searchQuery . '%');
            });
        }
        $this->staff = $query->get()->map(function ($s) {
            $s->days_remaining = 90 - now()->diffInDays($s->deleted_at);
            return $s;
        });
    }

    public function updated($name, $value)
    {
        if ($name == 'search_query') {
            $this->loadData();
        }
    }

    public function bulkRestore()
    {
        if (empty($this->selectedItems)) {
            return;
        }

        if ($this->currentTab == 'orders') {
            if (!Gate::allows('order_restore')) {
                $this->dispatch('alert', ['type' => 'error', 'message' => 'Unauthorized!']);
                return;
            }
            $orders = $this->getSelectedViewableTrashedOrders();
            DB::transaction(function () use ($orders) {
                foreach ($orders as $order) {
                    $order->restore();
                    OrderDetail::onlyTrashed()->where('order_id', $order->id)->restore();
                    OrderAddonDetail::onlyTrashed()->where('order_id', $order->id)->restore();
                    Payment::onlyTrashed()->where('order_id', $order->id)->restore();
                }
            });
        } elseif ($this->currentTab == 'customers') {
            if (!Gate::allows('customer_restore')) {
                $this->dispatch('alert', ['type' => 'error', 'message' => 'Unauthorized!']);
                return;
            }
            $customers = $this->getSelectedTrashedModels($this->getViewableTrashedCustomerQuery());
            Customer::onlyTrashed()->whereKey($customers->modelKeys())->restore();
        } elseif ($this->currentTab == 'staff') {
            if (!Gate::allows('user_restore')) {
                $this->dispatch('alert', ['type' => 'error', 'message' => 'Unauthorized!']);
                return;
            }
            $staff = $this->getSelectedTrashedModels($this->getTrashedStaffQuery());
            User::onlyTrashed()->whereKey($staff->modelKeys())->restore();
        }

        $this->selectedItems = [];
        $this->loadData();
        $this->dispatch('alert', ['type' => 'success', 'message' => 'Selected items restored successfully!']);
    }

    public function bulkForceDelete()
    {
        if (empty($this->selectedItems)) {
            return;
        }

        if ($this->currentTab == 'orders') {
            if (!Gate::allows('order_force_delete')) {
                $this->dispatch('alert', ['type' => 'error', 'message' => 'Unauthorized!']);
                return;
            }
            $orders = $this->getSelectedViewableTrashedOrders();
            DB::transaction(function () use ($orders) {
                foreach ($orders as $order) {
                    OrderDetail::onlyTrashed()->where('order_id', $order->id)->forceDelete();
                    OrderAddonDetail::onlyTrashed()->where('order_id', $order->id)->forceDelete();
                    Payment::onlyTrashed()->where('order_id', $order->id)->forceDelete();
                    $order->forceDelete();
                }
            });
        } elseif ($this->currentTab == 'customers') {
            if (!Gate::allows('customer_force_delete')) {
                $this->dispatch('alert', ['type' => 'error', 'message' => 'Unauthorized!']);
                return;
            }
            $customers = $this->getSelectedTrashedModels($this->getViewableTrashedCustomerQuery());
            Customer::onlyTrashed()->whereKey($customers->modelKeys())->forceDelete();
        } elseif ($this->currentTab == 'staff') {
            if (!Gate::allows('user_force_delete')) {
                $this->dispatch('alert', ['type' => 'error', 'message' => 'Unauthorized!']);
                return;
            }
            $staff = $this->getSelectedTrashedModels($this->getTrashedStaffQuery());
            User::onlyTrashed()->whereKey($staff->modelKeys())->forceDelete();
        }

        $this->selectedItems = [];
        $this->loadData();
        $this->dispatch('alert', ['type' => 'success', 'message' => 'Selected items permanently deleted!']);
    }

    public function emptyRecycleBin()
    {
        if ($this->currentTab == 'orders') {
            if (!Gate::allows('order_force_delete')) {
                $this->dispatch('alert', ['type' => 'error', 'message' => 'Unauthorized!']);
                return;
            }
            DB::transaction(function () {
                $orders = $this->getViewableTrashedOrderQuery()->get();
                foreach ($orders as $order) {
                    OrderDetail::onlyTrashed()->where('order_id', $order->id)->forceDelete();
                    OrderAddonDetail::onlyTrashed()->where('order_id', $order->id)->forceDelete();
                    Payment::onlyTrashed()->where('order_id', $order->id)->forceDelete();
                    $order->forceDelete();
                }
            });
        } elseif ($this->currentTab == 'customers') {
            if (!Gate::allows('customer_force_delete')) {
                $this->dispatch('alert', ['type' => 'error', 'message' => 'Unauthorized!']);
                return;
            }
            $this->getViewableTrashedCustomerQuery()->forceDelete();
        } elseif ($this->currentTab == 'staff') {
            if (!Gate::allows('user_force_delete')) {
                $this->dispatch('alert', ['type' => 'error', 'message' => 'Unauthorized!']);
                return;
            }
            $this->getTrashedStaffQuery()->forceDelete();
        }

        $this->selectedItems = [];
        $this->loadData();
        $this->dispatch('alert', ['type' => 'success', 'message' => 'Recycle bin emptied for this section!']);
    }

    public function restoreItem($id)
    {
        $this->selectedItems = [$id];
        $this->bulkRestore();
    }

    public function forceDeleteItem($id)
    {
        $this->selectedItems = [$id];
        $this->bulkForceDelete();
    }
}
