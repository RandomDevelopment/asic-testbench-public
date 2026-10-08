<?php

namespace App\Livewire;

use Illuminate\Contracts\View\View;
use Livewire\Component;

class Bench extends Component
{
    public function render(): View
    {
        return view('livewire.bench')->layout('components.layouts.app');
    }
}
