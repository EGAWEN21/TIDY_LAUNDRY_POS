<?php

namespace App\Livewire\Components;

use Livewire\Component;
use Illuminate\Support\Facades\Auth;
use App\Models\Translation;

class Sidebar extends Component
{
    public $lang;
    /* render the page */
    public function render()
    {
        return view('livewire.components.sidebar');
    }
    //Perform Logout
    public function logout()
    {
        $user = Auth::user();
        if ($user) {
            $user->tokens()->where('name', 'pos-pwa')->delete();
            $user->update(['current_session_id' => null]);
        }

        Auth::logout();
        request()->session()->invalidate();
        request()->session()->regenerateToken();

        return redirect('/');
    }
    /* process before render */
    public function mount()
    {
        if (session()->has('selected_language')) { /* if session has selected laugage*/
            $this->lang = Translation::where('id', session()->get('selected_language'))->first();
        } else {
            $this->lang = Translation::where('default', 1)->first();
        }
    }
}
