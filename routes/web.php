<?php

use App\Livewire\Bench;
use Illuminate\Support\Facades\Route;

Route::get('/health', fn () => response()->json(['status' => 'ok']))
    ->withoutMiddleware('web');

Route::redirect('/', '/bench');
Route::get('/bench', Bench::class)->name('bench');
foreach (['inventory' => 'Inventory', 'workflows' => 'Workflows', 'profiles' => 'Profiles', 'reports' => 'Reports', 'printers' => 'Printers', 'appliance' => 'Appliance status', 'administration' => 'Administration'] as $path => $title) {
    Route::view('/'.$path, 'placeholder', ['title' => $title])->name($path);
}
