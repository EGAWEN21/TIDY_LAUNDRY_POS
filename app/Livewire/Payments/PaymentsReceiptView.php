<?php

namespace App\Livewire\Payments;

use Livewire\Attributes\Title;
use Livewire\Component;
use App\Models\Translation;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Pagination\Cursor;
use App\Models\Payment;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;

class PaymentsReceiptView extends Component
{
    public $payments;
    public $search;
    public $lang;
    public $name;
    public $nextCursor;
    protected $currentCursor;
    public $hasMorePages;
    #[Locked]
    public $void_payment_id;
    public $void_reason = '';

    /* called before render */
    public function mount()
    {
        if (!Gate::allows('payment_list')) {
            abort(404);
        }
        $this->payments = new EloquentCollection();

        $this->loadPayments();

        if (session()->has('selected_language')) { /* if session has selected laugage*/
            $this->lang = Translation::where('id', session()->get('selected_language'))->first();
        } else {
            $this->lang = Translation::where('default', 1)->first();
        }
    }

    #[Title('Payment Receipts')]
    public function render()
    {
        return view('livewire.payments.payments-receipt-view');
    }

    public function loadPayments()
    {
        if ($this->hasMorePages !== null  && !$this->hasMorePages) {
            return;
        }
        $paymentlist = $this->filterdata();
        $this->payments->push(...$paymentlist->items());
        if ($this->hasMorePages = $paymentlist->hasMorePages()) {
            $this->nextCursor = $paymentlist->nextCursor()->encode();
        }
        $this->currentCursor = $paymentlist->cursor();
    }

    /* refresh the page */
    public function refresh()
    {
        /* if search query or order filter is empty */
        if ($this->search == '') {
            $this->payments = $this->payments->fresh();
        }
    }

    /* process while update */
    public function updated($name, $value)
    {
        if ($name == 'search' && $value != '') {

            \App\Models\Customer::where(function ($query) use ($value) {
                $query->where('name', 'like', '%' . sanitize_search($value) . '%')->orWhere('phone', 'like', '%' . sanitize_search($value) . '%');
            })->pluck('id')->toArray();

            $this->reloadPayments();
        } elseif ($name == 'search' && $value == '') {

            $this->payments = new EloquentCollection();
            $this->reloadPayments();
        }
    }
    private function visiblePaymentQuery(): Builder
    {
        $query = Payment::query();
        $viewableIds = Auth::user()->getViewableCustomerUserIds();

        if ($viewableIds !== 'all') {
            $query->whereHas('customer', function ($customerQuery) use ($viewableIds) {
                $customerQuery->whereIn('created_by', $viewableIds);
            });
        }

        return $query;
    }

    public function openVoid(int $paymentId): void
    {
        abort_unless(Gate::allows('payment_void'), 403);

        $payment = $this->visiblePaymentQuery()
            ->whereNull('reverses_payment_id')
            ->whereDoesntHave('reversal')
            ->findOrFail($paymentId);

        $this->void_payment_id = $payment->id;
        $this->void_reason = '';
    }

    public function voidPayment(): void
    {
        abort_unless(Gate::allows('payment_void'), 403);

        $this->validate([
            'void_reason' => ['required', 'string', 'max:1000'],
        ]);

        $payment = $this->visiblePaymentQuery()->findOrFail((int) $this->void_payment_id);

        try {
            \App\Actions\Payments\VoidPaymentAction::execute($payment, $this->void_reason);
        } catch (ValidationException $exception) {
            $this->addError('void_reason', $exception->validator->errors()->first('void_reason'));
            return;
        }

        $this->reset('void_payment_id', 'void_reason');
        $this->reloadPayments();
        $this->dispatch('closemodal');
        $this->dispatch('alert', ['type' => 'success', 'message' => 'Payment voided with an auditable reversal.']);
    }

    /* filter data on search */
    public function filterdata()
    {
        $query = $this->visiblePaymentQuery();

        if ($this->search && $this->search != '') {
            $search = $this->search;
            $customerIds = \App\Models\Customer::where(function ($q) use ($search) {
                $q->where('name', 'like', '%' . sanitize_search($search) . '%')
                  ->orWhere('phone', 'like', '%' . sanitize_search($search) . '%');
            })->pluck('id')->toArray();
            $query->whereIn('customer_id', $customerIds);
        }

        return $query->latest()->cursorPaginate(10, ['*'], 'cursor', Cursor::fromEncoded($this->nextCursor));
    }
    /* reload payment data */
    public function reloadPayments()
    {
        $this->payments = new EloquentCollection();
        $this->nextCursor = null;
        $this->hasMorePages = null;
        if ($this->hasMorePages !== null  && !$this->hasMorePages) {
            return;
        }
        $payments = $this->filterdata();
        $this->payments->push(...$payments->items());
        if ($this->hasMorePages = $payments->hasMorePages()) {
            $this->nextCursor = $payments->nextCursor()->encode();
        }
        $this->currentCursor = $payments->cursor();
    }
}
