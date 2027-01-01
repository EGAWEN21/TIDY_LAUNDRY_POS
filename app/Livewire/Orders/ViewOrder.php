<?php

namespace App\Livewire\Orders;

use Livewire\Attributes\Title;
use Livewire\Component;
use App\Models\Customer;
use App\Models\MasterSettings;
use App\Models\Order;
use App\Models\OrderAddonDetail;
use App\Models\OrderDetail;
use App\Models\Payment;
use App\Models\Translation;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Locked;

class ViewOrder extends Component
{
    public $order;
    #[Locked]
    public $order_id;
    public $orderdetails;
    public $orderaddons;
    public $lang;
    public $balance;
    public $total;
    public $customer;
    public $payments;
    public $sitename;
    public $address;
    public $phone;
    public $paid_amount;
    public $payment_type;
    public $zipcode;
    public $tax_number;
    public $store_email;
    public $notes;
    public $current_delivery_date;
    #[Title('View Order')]
    public function render()
    {
        return view('livewire.orders.view-order');
    }

    /* process before mount */
    public function mount($id)
    {
        if (!\Illuminate\Support\Facades\Gate::allows('order_view')) {
            abort(404);
        }
        $this->order = $this->getViewableOrder((int) $id);
        $this->order_id = $this->order->id;
        if ($this->order) {
            $this->current_delivery_date = \Carbon\Carbon::parse($this->order->delivery_date)->toDateString();
        }
        if (!$this->order) {
            abort(404);
        }
        $this->customer = Customer::where('id', $this->order->customer_id)->first();
        $this->orderaddons = OrderAddonDetail::where('order_id', $this->order->id)->get();
        $this->orderdetails = OrderDetail::where('order_id', $this->order->id)->get();
        $this->payments = Payment::where('order_id', $this->order->id)->get();
        $settings = new MasterSettings();
        $site = $settings->siteData();
        if (isset($site['default_application_name'])) {   /* if site  has default application name */
            $sitename = (($site['default_application_name']) && ($site['default_application_name'] != "")) ? $site['default_application_name'] : 'Tidy LMS';
            $this->sitename = $sitename;
        }
        if (isset($site['default_phone_number'])) {  /* if site has default phone number */
            $phone = (($site['default_phone_number']) && ($site['default_phone_number'] != "")) ? $site['default_phone_number'] : '123456789';
            $this->phone = $phone;
        }
        if (isset($site['default_address'])) {
            /* if site has default address */
            $address = (($site['default_address']) && ($site['default_address'] != "")) ? $site['default_address'] : 'Address';
            $this->address = $address;
        }
        if (isset($site['default_zip_code'])) {   /* if site has default zip code */
            $zipcode = (($site['default_zip_code']) && ($site['default_zip_code'] != "")) ? $site['default_zip_code'] : 'ZipCode';
            $this->zipcode = $zipcode;
        }
        if (isset($site['store_tax_number'])) {   /* if site has store tax number */
            $tax_number = (($site['store_tax_number']) && ($site['store_tax_number'] != "")) ? $site['store_tax_number'] : 'Tax Number';
            $this->tax_number = $tax_number;
        }
        if (isset($site['store_email'])) {   /* if site has store email */
            $store_email = (($site['store_email']) && ($site['store_email'] != "")) ? $site['store_email'] : 'store@store.com';
            $this->store_email = $store_email;
        }
        $this->balance = $this->order->total -  Payment::where('order_id', $this->order->id)->sum('received_amount');
        $this->paid_amount = $this->balance;
        if (session()->has('selected_language')) {   /* session has selected language */
            $this->lang = Translation::where('id', session()->get('selected_language'))->first();
        } else {
            $this->lang = Translation::where('default', 1)->first();
        }
    }

    private function getViewableOrder(int $orderId): Order
    {
        $query = Order::query();

        if (Auth::user()->user_type != 1 && Auth::user()->viewable_staff_orders !== 'all') {
            $viewableIds = [Auth::id()];
            if (!empty(Auth::user()->viewable_staff_orders)) {
                $viewableIds = array_merge($viewableIds, explode(',', Auth::user()->viewable_staff_orders));
            }
            $query->whereIn('created_by', $viewableIds);
        }

        return $query->findOrFail($orderId);
    }

    /* add the payment */
    public function addPayment()
    {
        abort_unless(\Illuminate\Support\Facades\Gate::allows('payment_create'), 403);
        $order = $this->getViewableOrder((int) $this->order_id);

        $this->validate([
            'paid_amount'   => 'required|numeric',
            'payment_type'  => 'required',
        ]);

        try {
            \App\Actions\Payments\ProcessPaymentAction::execute(
                $order,
                (float) $this->paid_amount,
                $this->payment_type,
                $this->notes
            );

            $this->payments = Payment::where('order_id', $order->id)->get();
            $this->balance = $order->total - Payment::where('order_id', $order->id)->sum('received_amount');
            $this->paid_amount = $this->balance;
            $this->notes = '';
            $this->payment_type = '';

            $this->dispatch('closemodal');
            $this->dispatch('alert', ['type' => 'success',  'message' => 'Payment Successfully Added!']);
        } catch (\Illuminate\Validation\ValidationException $e) {
            $this->addError('payment_type', $e->validator->errors()->first('payment_error') ?? $e->getMessage());
        }
    }
    /* change the status */
    public function changeStatus($status)
    {
        if (!\Illuminate\Support\Facades\Gate::allows('order_status_change')) {
            abort(404);
        }

        $order = $this->getViewableOrder((int) $this->order_id);
        $result = \App\Actions\Orders\ChangeOrderStatusAction::execute($order->id, $status);

        if (!$result['success']) {
            $this->dispatch('alert', ['type' => 'error', 'message' => $result['message']]);
            return;
        }

        if (isset($result['open_url'])) {
            $this->dispatch('open-url', [['url' => $result['open_url']]]);
        }

        if (isset($result['sms_error'])) {
            $this->dispatch('alert', ['type' => 'error', 'message' => $result['sms_error'], 'title' => 'SMS Error']);
        } else {
            $this->dispatch('alert', ['type' => 'success', 'message' => $result['message']]);
        }
    }

    public function changeDeliveryDate()
    {
        abort_unless(\Illuminate\Support\Facades\Gate::allows('order_edit'), 403);
        $order = $this->getViewableOrder((int) $this->order_id);

        if ($order) {
            $order->delivery_date = $this->current_delivery_date;
            $order->save();
            $this->order = $order;
            $this->emit('closemodal');
            $this->dispatch(
                'alert',
                ['type' => 'success',  'message' => 'Delivery date Updated!']
            );
        }
    }

    public $selected_items_to_split = [];
    public $split_payment_original = 0;
    public $split_payment_new = 0;

    public function triggerSplit()
    {
        if (!\Illuminate\Support\Facades\Gate::allows('order_split')) {
            $this->dispatch('alert', ['type' => 'error',  'message' => 'You do not have permission to split orders!']);
            return;
        }

        if (empty($this->selected_items_to_split)) {
            $this->dispatch('alert', ['type' => 'error',  'message' => 'Please select at least one item to split.']);
            return;
        }

        if (count($this->selected_items_to_split) == count($this->orderdetails)) {
            $this->dispatch('alert', ['type' => 'error',  'message' => 'Cannot split all items. Leave at least one item on the original order.']);
            return;
        }

        $order = $this->getViewableOrder((int) $this->order_id);
        $totalPayments = \App\Models\Payment::where('order_id', $order->id)->sum('received_amount');

        $allocations = [
            'original' => $totalPayments > 0 ? (float)$this->split_payment_original : 0,
            'new' => $totalPayments > 0 ? (float)$this->split_payment_new : 0,
        ];

        try {
            $newOrder = \App\Actions\Orders\SplitOrderAction::execute(
                $order->id,
                $this->selected_items_to_split,
                $allocations,
                Auth::id()
            );

            $this->dispatch('closemodal');
            $this->dispatch('alert', ['type' => 'success',  'message' => 'Order split successfully!']);

            // Redirect to the new order or refresh
            return redirect()->route('order.view', $order->id);

        } catch (\Exception $e) {
            $this->dispatch('alert', ['type' => 'error',  'message' => $e->getMessage()]);
        }
    }
}
