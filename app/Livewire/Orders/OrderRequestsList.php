<?php

namespace App\Livewire\Orders;

use Livewire\Component;
use App\Models\OrderRequest;
use App\Models\Translation;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;

class OrderRequestsList extends Component
{
    public $requests;
    public $lang;
    public $rejection_note;
    #[Locked]
    public $reject_id;

    #[Title('Order Requests')]
    public function render()
    {
        return view('livewire.orders.order-requests-list');
    }

    public function mount()
    {
        if (session()->has('selected_language')) {
            $this->lang = Translation::where('id', session()->get('selected_language'))->first();
        } else {
            $this->lang = Translation::where('default', 1)->first();
        }
        $this->loadRequests();
    }

    public function loadRequests()
    {
        if (Auth::user()->hasPermission('accept_reject_order') || Auth::user()->hasPermission('view_all_requests')) {
            $this->requests = OrderRequest::latest()->get();
        } else {
            $this->requests = OrderRequest::where('created_by', Auth::id())->latest()->get();
        }
    }

    public function acceptOrder($id)
    {
        if (!Auth::user()->hasPermission('accept_reject_order')) {
            abort(403);
        }

        DB::transaction(function () use ($id) {
            $req = OrderRequest::query()->lockForUpdate()->findOrFail((int) $id);
            abort_unless((int) $req->status === 0, 409, 'Only pending requests can be accepted.');

        $dto = \App\DTOs\OrderData::from($req->payload);

            // Use today (acceptance date) as the order date, not the original request date.
            // Preserve the original request creation timestamp for audit trail.
            $order = \App\Actions\Orders\CreateOrderAction::execute(
                $dto,
                $req->created_by,
                now()->toDateTimeString(),
                $req->created_at->toDateTimeString()
            );

            // Preserve UUID for idempotency
            if (!empty($req->uuid)) {
                $order->uuid = $req->uuid;
                $order->save();
            }

        $req->delete();
        });
        $this->loadRequests();
        $this->dispatch('alert', ['type' => 'success',  'message' => 'Order Request Accepted!']);
    }

    public function rejectModal($id)
    {
        if (!Auth::user()->hasPermission('accept_reject_order')) {
            abort(403);
        }

        $request = OrderRequest::findOrFail((int) $id);
        abort_unless((int) $request->status === 0, 409, 'Only pending requests can be rejected.');

        $this->reject_id = $request->id;
        $this->rejection_note = '';
    }

    public function rejectOrder()
    {
        if (!Auth::user()->hasPermission('accept_reject_order')) {
            abort(403);
        }

        $this->validate([
            'rejection_note' => 'required|string|max:1000'
        ]);

        $req = DB::transaction(function () {
            $request = OrderRequest::query()->lockForUpdate()->findOrFail((int) $this->reject_id);
            abort_unless((int) $request->status === 0, 409, 'Only pending requests can be rejected.');

            $request->status = 2;
            $request->rejection_reason = $this->rejection_note;
            $request->rejection_note = $this->rejection_note;
            $request->save();

            return $request;
        });

        if ($req->user) {
            $req->user->notify(new \App\Notifications\SystemNotification(
                'Order Request Rejected',
                "Your order request {$req->request_number} has been rejected. Reason: {$req->rejection_note}",
                'danger'
            ));
        }

        $this->dispatch('closemodal');
        $this->loadRequests();
        $this->dispatch('alert', ['type' => 'success',  'message' => 'Order Request Rejected.']);
    }

    public function deleteRequest($id)
    {
        $req = OrderRequest::findOrFail($id);
        if (!Auth::user()->hasPermission('delete_order_requests') && !Auth::user()->hasPermission('accept_reject_order') && $req->created_by != Auth::id()) {
            abort(403);
        }
        $req->delete();
        $this->loadRequests();
        $this->dispatch('alert', ['type' => 'success',  'message' => 'Order Request Deleted.']);
    }
}
