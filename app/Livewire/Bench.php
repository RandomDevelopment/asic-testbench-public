<?php

namespace App\Livewire;

use Illuminate\Contracts\View\View;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Component;

#[Layout('components.layouts.app')]
#[Title('Bench')]
class Bench extends Component
{
    public function render(): View
    {
        return view('livewire.bench');
    }
}
