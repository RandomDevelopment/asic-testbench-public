<?php

use App\Http\Controllers\SessionController;
use App\Livewire\Administration;
use App\Livewire\Bench;
use App\Livewire\Inventory;
use App\Livewire\ProfileEditor;
use App\Livewire\WorkflowIndex;
use Illuminate\Support\Facades\Route;

Route::get('/health', fn () => response()->json(['status' => 'ok']))
    ->withoutMiddleware('web');

Route::view('/login', 'login')->middleware('guest')->name('login');
Route::post('/login', [SessionController::class, 'store'])->middleware('guest');
Route::post('/logout', [SessionController::class, 'destroy'])->middleware('auth');
Route::middleware('auth')->group(function () {
    Route::redirect('/', '/bench');
    Route::get('/administration', Administration::class)->middleware('can:administrative-configuration')->name('administration');
    Route::get('/bench', Bench::class)->name('bench');
    Route::get('/profiles', ProfileEditor::class)->name('profiles');
    Route::get('/inventory', Inventory::class)->name('inventory');
    Route::get('/workflows', WorkflowIndex::class)->name('workflows');
    foreach (['reports' => 'Reports', 'printers' => 'Printers', 'appliance' => 'Appliance status'] as $path => $title) {
        Route::view('/'.$path, 'placeholder', ['title' => $title])->name($path);
    }

});
