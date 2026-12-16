<?php

use App\Http\Controllers\GameNightCalendarController;
use App\Http\Controllers\GroupCoverController;
use App\Http\Controllers\GroupJoinInvitationController;
use App\Http\Controllers\UserAvatarController;
use Illuminate\Support\Facades\Route;

Route::view('/', 'welcome')->name('home');

Route::get('group-invitations/{token}', [GroupJoinInvitationController::class, 'show'])->name('group-invitations.show');
Route::post('group-invitations/{token}', [GroupJoinInvitationController::class, 'start'])->middleware('throttle:20,1')->name('group-invitations.start');
Route::get('group-invitations/{token}/continue', [GroupJoinInvitationController::class, 'continue'])->middleware('auth')->name('group-invitations.continue');

Route::get('players/{user:player_code}/avatar', [UserAvatarController::class, 'show'])->middleware('auth')->name('avatars.show');
Route::get('profile/avatar-preview/{key}', [UserAvatarController::class, 'preview'])->middleware('auth')->whereUuid('key')->name('avatars.preview');

Route::livewire('support', 'pages::support')->middleware('auth')->name('support.index');
Route::livewire('admin', 'pages::admin')->middleware(['auth', 'verified', 'can:administer-support'])->name('admin.index');

Route::middleware(['auth', 'verified'])->group(function () {
    Route::livewire('friends', 'pages::friends')->name('friends.index');
    Route::livewire('scorecard-designs', 'pages::scorecard-designs.index')->name('scorecard-designs.index');
    Route::livewire('scorecard-designs/create', 'pages::scorecard-designs.choose-game')->name('scorecard-designs.create');
    Route::livewire('scorecard-designs/build', 'pages::scorecard-designs.edit')->name('scorecard-designs.build');
    Route::livewire('scorecard-designs/games/{gameKey}', 'pages::scorecard-designs.game')->where('gameKey', '[a-f0-9]{64}')->name('scorecard-designs.game');
    Route::livewire('scorecard-designs/{template}/edit', 'pages::scorecard-designs.edit')->name('scorecard-designs.edit');
    Route::livewire('scorecard-designs/{template}', 'pages::scorecard-designs.show')->name('scorecard-designs.show');
    Route::livewire('scorecards/{scorecard}', 'pages::scorecards.show')->name('scorecards.show');
    Route::livewire('plays', 'pages::play-history')->name('plays.index');
    Route::livewire('collection', 'pages::collection')->name('collection.index');

    Route::livewire('groups', 'pages::groups.index')->name('groups.index');
    Route::livewire('groups/{group}/stats', 'pages::groups.stats')->name('groups.stats');
    Route::get('groups/{group}/cover', GroupCoverController::class)->name('groups.cover');
    Route::livewire('groups/{group}', 'pages::groups.show')->name('groups.show');

    Route::livewire('game-nights', 'pages::game-nights.index')->name('game-nights.index');
    Route::livewire('groups/{group}/game-nights/create', 'pages::game-nights.create')->name('game-nights.create');
    Route::livewire('game-nights/{gameNight}', 'pages::game-nights.show')->name('game-nights.show');
    Route::get('game-nights/{gameNight}/calendar', GameNightCalendarController::class)->name('game-nights.calendar');
    Route::livewire('game-nights/{gameNight}/edit', 'pages::game-nights.edit')->name('game-nights.edit');

    Route::livewire('dashboard', 'pages::dashboard')->name('dashboard');
});

require __DIR__.'/settings.php';
