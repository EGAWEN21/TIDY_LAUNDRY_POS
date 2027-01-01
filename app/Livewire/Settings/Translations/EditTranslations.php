<?php

namespace App\Livewire\Settings\Translations;

use Livewire\Component;
use App\Models\Translation;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;

class EditTranslations extends Component
{
    public $data = [];
    public $name;
    public $is_active = 1;
    public $default;
    public $translation;
    public $is_rtl;
    public $lang;
    #[Locked]
    public $current_id;
    /* render the content */
    #[Title('Edit Translations')]
    public function render()
    {
        return view('livewire.settings.translations.edit-translations');
    }
    /* process before mount */
    public function mount($id)
    {
        if (!Gate::allows('translation_edit')) {
            abort(404);
        }
        $translation = Translation::findOrFail($id);
        $this->current_id = $translation->id;
        $this->initialData();
        if (session()->has('selected_language')) {
            /* if the session has selected language */
            $this->lang = \App\Models\Translation::where('id', session()->get('selected_language'))->first();
        } else {
            /* if the session has no selected language */
            $this->lang = \App\Models\Translation::where('default', 1)->first();
        }
    }
    /* set initial Data */
    public function initialData()
    {
        $translation = Translation::findOrFail($this->current_id);
        $this->data = $translation->data;
        $this->name = $translation->name;
        $this->is_active = $translation->is_active;
        $this->default = $translation->default ? true : false;
        $this->translation = $translation;
        $this->is_rtl = $translation->is_rtl ? true : false;
    }
    /* save the content */
    public function save()
    {
        Gate::authorize('translation_edit');
        $this->validate([
            'name'  => 'required',
            'data.*' => 'required'
        ]);
        DB::transaction(function (): void {
            $translation = Translation::query()->lockForUpdate()->findOrFail($this->current_id);
            if ($this->default && $translation->default == 0) {
                Translation::where('default', 1)->update(['default' => 0]);
            }
            /* if active is 0 */
            if (!$this->is_active) {
                $this->default = 0;
            }
            if ($this->is_rtl == null || !$this->is_rtl) {
                $this->is_rtl = 0;
            }
            $translation->name = $this->name;
            $translation->data = $this->data;
            $translation->is_active = $this->is_active;
            $translation->default = $this->default;
            $translation->is_rtl = $this->is_rtl;
            $translation->save();
            $this->translation = $translation;
        });
        return redirect('/admin/settings/translations');
    }
}
