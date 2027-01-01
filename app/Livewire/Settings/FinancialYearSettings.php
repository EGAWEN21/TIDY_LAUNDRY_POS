<?php

namespace App\Livewire\Settings;

use Livewire\Component;
use App\Models\FinancialYear;
use App\Models\Translation;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;

class FinancialYearSettings extends Component
{
    public $years;
    public $name;
    public $start_date;
    public $end_date;
    public $year;
    public $edityear;
    #[Locked]
    public $edit_year_id;
    public $search_query;
    public $lang;
    /* render the page */
    #[Title('Financial Year Settings')]
    public function render()
    {
        return view('livewire.settings.financial-year-settings');
    }
    /* process before render */
    public function mount()
    {
        if (!\Illuminate\Support\Facades\Gate::allows('setting_financial_year')) {
            abort(404);
        }
        $this->years = FinancialYear::orderBy('year', 'DESC')->get();
        $this->start_date = Carbon::today()->month(4)->startOfMonth()->toDateString();
        $this->end_date = Carbon::today()->month(3)->endOfMonth()->addYear(1)->toDateString();
        $this->year = Carbon::today()->format('Y');
        if (session()->has('selected_language')) {  /*if session has selected language */
            $this->lang = Translation::where('id', session()->get('selected_language'))->first();
        } else {
            /* if session has no selected language */
            $this->lang = Translation::where('default', 1)->first();
        }
    }
    /* create financial year */
    public function create()
    {
        Gate::authorize('setting_financial_year');
        $this->validate([
            'year' => 'required',
            'start_date'    => 'required',
            'end_date'  => 'required',
        ]);
        FinancialYear::create([
            'year'  => $this->year,
            'starting_date'    => $this->start_date,
            'ending_date'  => $this->end_date
        ]);
        $this->dispatch('closemodal');
        $this->dispatch(
            'alert',
            ['type' => 'success',  'message' => 'Financial Year has been created!']
        );
        $this->years = FinancialYear::orderBy('year', 'DESC')->get();
        $this->start_date = Carbon::today()->month(4)->startOfMonth()->toDateString();
        $this->end_date = Carbon::today()->month(3)->endOfMonth()->addYear(1)->toDateString();
        $this->year = Carbon::today()->format('Y');
    }
    /* set the content for edit */
    public function edit($id)
    {
        Gate::authorize('setting_financial_year');
        $this->resetErrorBag();
        $this->edityear = FinancialYear::findOrFail($id);
        $this->edit_year_id = $this->edityear->id;
        $this->start_date = $this->edityear->starting_date;
        $this->end_date = $this->edityear->ending_date;
        $this->year = $this->edityear->year;
    }
    /* update financial year */
    public function update()
    {
        Gate::authorize('setting_financial_year');
        $this->validate([
            'year' => 'required',
            'start_date' => 'required',
            'end_date' => 'required',
        ]);
        $financialYear = FinancialYear::findOrFail($this->edit_year_id);
        /* if edityear is exists */
        if ($financialYear) {
            $financialYear->starting_date = $this->start_date;
            $financialYear->ending_date = $this->end_date;
            $financialYear->year = $this->year;
            $financialYear->save();
            $this->dispatch('closemodal');
            $this->dispatch(
                'alert',
                ['type' => 'success',  'message' => 'Financial Year has been updated!']
            );
            $this->years = FinancialYear::orderBy('year', 'DESC')->get();
            $this->start_date = Carbon::today()->month(4)->startOfMonth()->toDateString();
            $this->end_date = Carbon::today()->month(3)->endOfMonth()->addYear(1)->toDateString();
            $this->year = '';
        }
    }
    /* process while change the content*/
    public function updated($name, $value)
    {
        /* if the updated element is search_query */
        if ($name == 'search_query' && $value != '') {
            $this->years = FinancialYear::where('year', 'like', '%' . sanitize_search($value) . '%')->get();
        } elseif ($name == 'search_query' && $value == '') {
            $this->years = FinancialYear::latest()->get();
        }
    }
    /* reset input fields */
    public function resetFields()
    {
        $this->resetErrorBag();
        $this->start_date = Carbon::today()->month(4)->startOfMonth()->toDateString();
        $this->end_date = Carbon::today()->month(3)->endOfMonth()->addYear(1)->toDateString();
        $this->year = Carbon::today()->format('Y');
    }
}
