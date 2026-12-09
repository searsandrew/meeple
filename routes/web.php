<?php

use Illuminate\Support\Facades\Route;

Route::view('/', 'welcome')->name('home');

Route::middleware(['auth', 'verified'])->group(function () {
    Route::livewire('groups', 'pages::groups.index')->name('groups.index');
    Route::livewire('groups/{group}', 'pages::groups.show')->name('groups.show');

    Route::view('dashboard', 'dashboard')->name('dashboard');
});

require __DIR__.'/settings.php';
