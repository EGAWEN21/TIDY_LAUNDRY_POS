<?php

namespace App\Livewire\Service;

use Livewire\Component;
use App\Models\Addon;
use App\Models\Translation;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;

class ServiceAddonsList extends Component
{
    public $name;
    public $price;
    public $addon;
    #[Locked]
    public $addon_id;
    public $addons;
    public $is_active = 1;
    public $search_query;
    public $lang;
    /* render the page */
    #[Title('Service Addons')]
    public function render()
    {
        return view('livewire.service.service-addons-list');
    }
    /* process before render */
    public function mount()
    {
        if (!\Illuminate\Support\Facades\Gate::allows('addon_list')) {
            abort(404);
        }
        $this->addons = Addon::latest()->get();
        if (session()->has('selected_language')) {   /* if session has selected language */
            $this->lang = Translation::where('id', session()->get('selected_language'))->first();
        } else {
            /* if session has no selected language */
            $this->lang = Translation::where('default', 1)->first();
        }
    }
    /* create service addon */
    public function create()
    {
        Gate::authorize('addon_create');
        $this->validate([
            'name' => 'required',
            'price' => 'required|numeric'
        ]);
        Addon::create([
            'addon_name'  => $this->name,
            'addon_price' => $this->price,
            'is_active' => $this->is_active ? 1 : 0
        ]);
        $this->name = '';
        $this->price = '';
        $this->is_active = 1;
        $this->addons = Addon::latest()->get();
        $this->dispatch('closemodal');
    }
    /* set content to edit */
    public function edit($id)
    {
        Gate::authorize('addon_edit');
        $this->resetErrorBag();
        $this->addon = Addon::findOrFail($id);
        $this->addon_id = $this->addon->id;
        $this->name = $this->addon->addon_name;
        $this->price = $this->addon->addon_price;

    }
    /* update addon */
    public function update()
    {
        Gate::authorize('addon_edit');
        $this->validate([
            'name' => 'required',
            'price' => 'required|numeric'
        ]);
        $addon = Addon::findOrFail($this->addon_id);
        $addon->addon_name = $this->name;
        $addon->addon_price = $this->price;
        $addon->is_active = $this->is_active ?? 0;
        $addon->save();
        $this->name = '';
        $this->price = '';
        $this->addons = Addon::latest()->get();
        $this->dispatch('closemodal');
    }
    /* process while change the element */
    public function updated($name, $value)
    {
        /* if the updated value is search_query */
        if ($name == 'search_query' && $value != '') {
            $this->addons = Addon::where('addon_name', 'like', '%' . sanitize_search($value) . '%')->get();
        } elseif ($name == 'search_query' && $value == '') {
            $this->addons = Addon::latest()->get();

        }
    }
    /* delete addon */
    public function delete($id)
    {
        Gate::authorize('addon_delete');
        $addon = Addon::findOrFail($id);
        if (\App\Models\OrderAddonDetail::where('addon_id', $addon->id)->doesntExist()) {
            /* if addon has any childen */
            $addon->delete();
            $this->dispatch(
                'alert',
                ['type' => 'success',  'message' => 'AddOn deleted Successfully!']
            );
        } else {
            /* if addon has no children */
            $this->dispatch(
                'alert',
                ['type' => 'error',  'message' => 'Addon deletion restricted!']
            );
        }
        $this->addons = Addon::latest()->get();
    }
    //Reset Fields
    public function resetFields()
    {
        $this->name = '';
        $this->price = '';
        $this->is_active = 1;
        $this->addon = null;
        $this->addon_id = null;
        $this->resetErrorBag();
    }
}
