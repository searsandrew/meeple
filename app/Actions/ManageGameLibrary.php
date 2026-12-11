<?php

namespace App\Actions;

use App\Models\Game;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

class ManageGameLibrary
{
    public function add(User $user, string $name): Game
    {
        $name = preg_replace('/\s+/u', ' ', trim($name)) ?? '';
        Validator::make(['gameName' => $name], ['gameName' => ['required', 'string', 'max:255']])->validate();

        return DB::transaction(function () use ($user, $name): Game {
            $user = User::query()->lockForUpdate()->findOrFail($user->id);
            $key = hash('sha256', mb_strtolower($name));
            $existing = $user->collectionGames()->whereRaw('LOWER(games.name) = ?', [mb_strtolower($name)])->first();
            $game = $existing ?? Game::query()->firstOrCreate(['owner_id' => $user->id, 'name_key' => $key], ['name' => $name]);
            $user->collectionGames()->syncWithoutDetaching([$game->id => ['manually_owned' => true]]);

            return $game;
        }, 5);
    }

    public function addFromEvent(User $user, string $names): void
    {
        $games = array_values(array_filter(array_map('trim', preg_split('/\R/u', $names) ?: []), fn (string $name): bool => $name !== ''));
        Validator::make(['form.games' => $games], [
            'form.games' => ['array', 'max:20'],
            'form.games.*' => ['string', 'max:255'],
        ])->validate();
        foreach ($games as $name) {
            $this->add($user, $name);
        }
    }
}
