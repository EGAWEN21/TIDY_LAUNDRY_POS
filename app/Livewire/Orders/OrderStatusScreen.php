<?php

namespace App\Livewire\Orders;

use Livewire\Attributes\Title;
use Livewire\Component;
use App\Models\Order;
use App\Models\Translation;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;

class OrderStatusScreen extends Component
{
    public $orders;
    public $pending_orders;
    public $processing_orders;
    public $ready_orders;
    public $lang;
    public $dateFilter = 'today';
    #[Title('Order Status Screen')]
    public function render()
    {
        $pending_orders = $this->visibleOrderQuery()->where('status', 0)->latest();
        $processing_orders = $this->visibleOrderQuery()->where('status', 1)->latest();
        $ready_orders = $this->visibleOrderQuery()->where('status', 2)->latest();

        switch ($this->dateFilter) {
            case 'today':
                $startDate = Carbon::today()->startOfDay()->toDateString();
                $endDate = Carbon::today()->endOfDay()->toDateString();
                $pending_orders->whereDate('order_date', $startDate);
                $processing_orders->whereDate('order_date', $startDate);
                $ready_orders->whereDate('order_date', $startDate);
                break;
            case 'weekly':
                $startDate = Carbon::now()->startOfWeek()->startOfDay();
                $endDate = Carbon::now()->endOfWeek()->endOfDay();
                $pending_orders->whereDate('order_date', '>=', $startDate)->whereDate('order_date', '<=', $endDate);
                $processing_orders->whereDate('order_date', '>=', $startDate)->whereDate('order_date', '<=', $endDate);
                $ready_orders->whereDate('order_date', '>=', $startDate)->whereDate('order_date', '<=', $endDate);
                break;
            case 'monthly':
                $startDate = Carbon::now()->startOfMonth()->startOfDay();
                $endDate = Carbon::now()->endOfMonth()->endOfDay();
                $pending_orders->whereDate('order_date', '>=', $startDate)->whereDate('order_date', '<=', $endDate);
                $processing_orders->whereDate('order_date', '>=', $startDate)->whereDate('order_date', '<=', $endDate);
                $ready_orders->whereDate('order_date', '>=', $startDate)->whereDate('order_date', '<=', $endDate);
                break;
        }
        $this->pending_orders = $pending_orders->get();
        $this->processing_orders = $processing_orders->get();
        $this->ready_orders = $ready_orders->get();
        return view('livewire.orders.order-status-screen');
    }

    /* process before render */
    public function mount()
    {
        if (!Gate::allows('order_status_change')) {
            abort(404);
        }
        if (session()->has('selected_language')) {  /* if session has selected language */
            $this->lang = Translation::where('id', session()->get('selected_language'))->first();
        } else {
            /* if session has no selected language */
            $this->lang = Translation::where('default', 1)->first();
        }


    }
    public function changestatus($order, $status)
    {
        if (!Gate::allows('order_status_change')) {
            abort(404);
        }

        $target = $this->visibleOrderQuery()->findOrFail((int) $order);
        $statusInt = match ($status) {
            'processing' => 1,
            'ready' => 2,
            'pending' => 0,
            default => abort(422),
        };

        $result = \App\Actions\Orders\ChangeOrderStatusAction::execute($target->id, $statusInt);

        if (!$result['success']) {
            $this->dispatch('alert', ['type' => 'error', 'message' => $result['message']]);
            return;
        }

        if (isset($result['open_url'])) {
            $this->dispatch('open-url', [['url' => $result['open_url']]]);
        }

        if (isset($result['sms_error'])) {
            $this->dispatch('alert', ['type' => 'error', 'message' => $result['sms_error'], 'title' => 'SMS Error']);
        }
    }

    private function visibleOrderQuery(): Builder
    {
        $query = Order::query();
        $user = Auth::user();

        if ($user->user_type != 1 && $user->viewable_staff_orders !== 'all') {
            $viewableIds = [$user->id];
            if (!empty($user->viewable_staff_orders)) {
                $viewableIds = array_merge($viewableIds, explode(',', $user->viewable_staff_orders));
            }
            $query->whereIn('created_by', $viewableIds);
        }

        return $query;
    }
}
