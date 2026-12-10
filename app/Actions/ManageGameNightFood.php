<?php

namespace App\Actions;

use App\Models\GameNight;
use App\Models\GameNightFoodItem;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

class ManageGameNightFood
{
    public function create(GameNight $gameNight, User $user, string $name, string $notes, bool $claim): void
    {
        DB::transaction(function () use ($gameNight, $user, $name, $notes, $claim): void {
            $event = GameNight::query()->lockForUpdate()->findOrFail($gameNight->id);
            Gate::forUser($user)->authorize($claim ? 'contributeFood' : 'update', $event);
            $data = Validator::make(['foodName' => trim($name), 'foodNotes' => trim($notes)], [
                'foodName' => ['required', 'string', 'max:100'],
                'foodNotes' => ['nullable', 'string', 'max:500'],
            ])->validate();
            $key = 'game-night-food:'.$user->id;
            if (RateLimiter::tooManyAttempts($key, 20)) {
                throw ValidationException::withMessages(['foodName' => __('Please wait a minute before adding more items.')]);
            }
            RateLimiter::hit($key, 60);
            $item = new GameNightFoodItem(['name' => $data['foodName'], 'notes' => $data['foodNotes']]);
            $item->gameNight()->associate($event);
            $item->author()->associate($user);
            if ($claim) {
                $item->claimant()->associate($user);
            }
            $item->save();
        }, 5);
    }

    public function update(GameNight $gameNight, User $user, int $itemId, string $name, string $notes): void
    {
        DB::transaction(function () use ($gameNight, $user, $itemId, $name, $notes): void {
            $event = GameNight::query()->lockForUpdate()->findOrFail($gameNight->id);
            Gate::forUser($user)->authorize('view', $event);
            $item = $event->foodItems()->lockForUpdate()->findOrFail($itemId);
            Gate::forUser($user)->authorize('update', $item);
            $data = Validator::make(['editName' => trim($name), 'editNotes' => trim($notes)], [
                'editName' => ['required', 'string', 'max:100'],
                'editNotes' => ['nullable', 'string', 'max:500'],
            ])->validate();
            $item->update(['name' => $data['editName'], 'notes' => $data['editNotes']]);
        }, 5);
    }

    public function claim(GameNight $gameNight, User $user, int $itemId): void
    {
        DB::transaction(function () use ($gameNight, $user, $itemId): void {
            $event = GameNight::query()->lockForUpdate()->findOrFail($gameNight->id);
            Gate::forUser($user)->authorize('contributeFood', $event);
            $item = $event->foodItems()->lockForUpdate()->findOrFail($itemId);
            if ($item->claimed_by_id !== null && $item->claimed_by_id !== $user->id) {
                throw ValidationException::withMessages(['food' => __('Someone else has already claimed this item. Please choose another.')]);
            }
            $item->claimant()->associate($user);
            $item->save();
        }, 5);
    }

    public function release(GameNight $gameNight, User $user, int $itemId): void
    {
        DB::transaction(function () use ($gameNight, $user, $itemId): void {
            $event = GameNight::query()->lockForUpdate()->findOrFail($gameNight->id);
            Gate::forUser($user)->authorize('view', $event);
            $item = $event->foodItems()->lockForUpdate()->findOrFail($itemId);
            Gate::forUser($user)->authorize('release', $item);
            $item->claimant()->dissociate();
            $item->save();
        }, 5);
    }

    public function delete(GameNight $gameNight, User $user, int $itemId): void
    {
        DB::transaction(function () use ($gameNight, $user, $itemId): void {
            $event = GameNight::query()->lockForUpdate()->findOrFail($gameNight->id);
            Gate::forUser($user)->authorize('view', $event);
            $item = $event->foodItems()->lockForUpdate()->findOrFail($itemId);
            Gate::forUser($user)->authorize('delete', $item);
            $item->delete();
        }, 5);
    }
}
