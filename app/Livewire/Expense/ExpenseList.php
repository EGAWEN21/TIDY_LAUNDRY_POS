<?php

namespace App\Livewire\Expense;

use Livewire\Attributes\Title;
use Livewire\Component;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Carbon\Carbon;
use App\Models\Expense;
use App\Models\ExpenseCategory;
use App\Models\Translation;
use Illuminate\Database\Eloquent\Builder;
use Livewire\Attributes\Locked;

class ExpenseList extends Component
{
    #[Title('Expenses')]
    public $expense_category_id;
    public $expense_amount;
    public $expense_date;
    public $payment_mode;
    public $tax_included = 0;
    public $expenses;
    public $tax_percentage;
    public $note;
    public $search;
    public $lang;
    public $expense;
    #[Locked]
    public $expense_id;
    public $editMode = false;
    /* validation rules */
    protected $rules = [
        'expense_category_id' => 'required',
        'expense_date' => 'required',
        'expense_amount' => 'required',
        'tax_included' => 'required',
        'payment_mode'  => 'required'
    ];
    /* called before render */
    public function mount()
    {
        if (!\Illuminate\Support\Facades\Gate::allows('expense_list')) {
            abort(404);
        }
        if (Auth::user()->user_type == 1) {
            $this->expenses = Expense::latest()->get();
        } else {
            $this->expenses = Expense::latest()->where('created_by', Auth::user()->id)->get();
        }

        $this->tax_included = 0;
        $this->expense_date = \Carbon\Carbon::today()->toDateString();
        if (session()->has('selected_language')) {  /* if session has selected language */
            $this->lang = Translation::where('id', session()->get('selected_language'))->first();
        } else {
            /* if session has no selected language */
            $this->lang = Translation::where('default', 1)->first();
        }
    }
    /* render the page */
    public function render()
    {
        return view('livewire.expense.expense-list');
    }
    /* reset fields */
    public function resetInputFields()
    {
        $this->expense_category_id = '';
        $this->expense_amount = '';
        $this->expense_date = '';
        $this->payment_mode = "";
        $this->tax_included = 0;
        $this->tax_percentage = "";
        $this->note = "";
        $this->expense_date = Carbon::today()->toDateString()   ;
        $this->resetErrorBag();
    }
    /* store the expense details */
    public function store()
    {
        Gate::authorize('expense_create');
        /* if edit mode is false */
        $this->validate();
        $this->visibleExpenseCategories()->findOrFail($this->expense_category_id);
        $expense = new Expense();
        if ($this->tax_included == 1) {
            /* if tax is included */
            $this->validate([
                'tax_percentage' => 'required|numeric',
            ]);
            $expense->tax_percentage = $this->tax_percentage ?? 0.00;
        }
        $expense->expense_category_id = $this->expense_category_id;
        $expense->expense_amount = $this->expense_amount;
        $expense->expense_date = $this->expense_date;
        $expense->payment_mode = $this->payment_mode;
        $expense->tax_included = ($this->tax_included);
        $expense->financial_year_id = resolveFinancialYearId($this->expense_date);
        $expense->note = $this->note;
        $expense->created_by = Auth::user()->id;
        $expense->save();
        if (Auth::user()->user_type == 1) {
            $this->expenses = Expense::latest()->get();
        } else {
            $this->expenses = Expense::latest()->where('created_by', Auth::user()->id)->get();
        }
        $this->resetInputFields();
        $this->dispatch('closemodal');
        $this->dispatch(
            'alert',
            ['type' => 'success',  'message' => 'Expense Category has been created!']
        );

    }
    /* process when update the element */
    public function updated($name, $value)
    {
        //Set data to null if value is an empty string
        if ($value == '') {
            data_set($this, $name, null);
        }
        /* if updated element is search */
        if ($name == 'search' && $value != '') {
            $this->expenses = Expense::where(function ($query) use ($value) {
                $query->where('expense_amount', $value);
            })->get();

            if (Auth::user()->user_type == 1) {
                $this->expenses = Expense::where(function ($query) use ($value) {
                    $query->where('expense_amount', $value);
                })->get();
            } else {
                $this->expenses = Expense::where('created_by', Auth::user()->id)->where(function ($query) use ($value) {
                    $query->where('expense_amount', $value);
                })->get();
            }

        } else {
            if (Auth::user()->user_type == 1) {
                $this->expenses = Expense::latest()->get();
            } else {
                $this->expenses = Expense::latest()->where('created_by', Auth::user()->id)->get();
            }
        }
        /* if updated element is tax_included */
        if ($name == 'tax_included' && $value != '') {
            $this->tax_included = $value;
        }
    }
    /* set the content to edit */
    public function edit($id)
    {
        Gate::authorize('expense_edit');
        $this->editMode = true;
        $this->expense = $this->visibleExpenses()->findOrFail($id);
        $this->expense_id = $this->expense->id;
        $this->expense_amount = $this->expense->expense_amount ;
        $this->expense_date = $this->expense->expense_date;
        $this->payment_mode = ($this->expense->payment_mode) ? $this->expense->payment_mode : 0;
        $this->tax_included = $this->expense->tax_included;
        $this->tax_percentage = ($this->expense->tax_percentage) ? $this->expense->tax_percentage : 0;
        $this->expense_category_id = $this->expense->expense_category_id;
        $this->note = $this->expense->note;
    }
    /* update expense */
    public function update()
    {
        Gate::authorize('expense_edit');
        $this->validate();
        $this->visibleExpenseCategories()->findOrFail($this->expense_category_id);
        $expense = $this->visibleExpenses()->findOrFail($this->expense_id);
        if ($this->tax_included == 1) { /* if tax is included */
            $this->validate([
                'tax_percentage' => 'required|numeric',
            ]);
        }

        $expense->expense_category_id = $this->expense_category_id;
        $expense->expense_amount = $this->expense_amount;
        $expense->expense_date = $this->expense_date;
        $expense->payment_mode = $this->payment_mode;
        $expense->tax_included = ($this->tax_included);
        if ($this->tax_included == 1) {
            /* if tax is included */
            $expense->tax_percentage = $this->tax_percentage;
        } else {
            /* if tax is not included */
            $expense->tax_percentage = 0;
        }
        $expense->note = $this->note;
        $expense->save();
        if (Auth::user()->user_type == 1) {
            $this->expenses = Expense::latest()->get();
        } else {
            $this->expenses = Expense::latest()->where('created_by', Auth::user()->id)->get();
        }

        $this->resetInputFields();
        $this->editMode = false;
        $this->dispatch('closemodal');
        $this->dispatch(
            'alert',
            ['type' => 'success',  'message' => 'Expense Updated has been updated!']
        );

    }
    /* expense delete */
    public function delete($id)
    {
        Gate::authorize('expense_delete');
        $this->visibleExpenses()->findOrFail($id)->delete();
        $this->dispatch(
            'alert',
            ['type' => 'success',  'message' => 'Expense deleted Successfully!']
        );
        if (Auth::user()->user_type == 1) {
            $this->expenses = Expense::latest()->get();
        } else {
            $this->expenses = Expense::latest()->where('created_by', Auth::user()->id)->get();
        }
    }

    private function visibleExpenses(): Builder
    {
        $query = Expense::query();

        if (Auth::user()->user_type != 1) {
            $query->where('created_by', Auth::id());
        }

        return $query;
    }

    private function visibleExpenseCategories(): Builder
    {
        $query = ExpenseCategory::query();

        if (Auth::user()->user_type != 1) {
            $query->where('created_by', Auth::id());
        }

        return $query;
    }
}
