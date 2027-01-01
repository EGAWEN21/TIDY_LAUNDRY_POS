<?php

namespace App\Livewire\Auth;

use Livewire\Component;
use Illuminate\Support\Facades\Auth;

class Logout extends Component
{
    public function render()
    {
        return view('livewire.auth.logout');
    }
    //Perform Logout
    public function mount()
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
}
