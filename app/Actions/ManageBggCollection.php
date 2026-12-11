<?php

namespace App\Actions;

use App\Jobs\ImportBggCollection;
use App\Models\BggCollectionStatus;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class ManageBggCollection
{
    public function saveUsername(User $user, string $username): void
    {
        $username = trim($username);
        Validator::make(['bggUsername' => $username], [
            'bggUsername' => ['nullable', 'string', 'max:100', 'not_regex:~[\x00-\x1F\x7F/:?&#]~u'],
        ])->validate();
        DB::transaction(function () use ($user, $username): void {
            $user = User::query()->lockForUpdate()->findOrFail($user->id);
            if (($user->bgg_username ?? '') === $username) {
                return;
            }
            $user->bgg_username = $username === '' ? null : $username;
            $user->bgg_collection_status = BggCollectionStatus::NotImported;
            $user->bgg_import_token = null;
            $user->bgg_collection_requested_at = null;
            $user->bgg_collection_synced_at = null;
            $user->bgg_collection_error = null;
            $user->save();
            $ids = $user->collectionGames()->whereNotNull('bgg_id')->wherePivot('manually_owned', false)->pluck('games.id');
            $user->collectionGames()->detach($ids);
        }, 5);
    }

    public function refresh(User $user, BoardGameGeek $bgg): void
    {
        if (! $bgg->configured()) {
            throw ValidationException::withMessages(['collection' => __('BGG imports are unavailable right now. Your saved collection is still available.')]);
        }
        DB::transaction(function () use ($user): void {
            $user = User::query()->lockForUpdate()->findOrFail($user->id);
            if (blank($user->bgg_username)) {
                throw ValidationException::withMessages(['bggUsername' => __('Save your BGG username before importing.')]);
            }
            if ($user->collectionImportInProgress()) {
                return;
            }
            $key = 'bgg:collection-refresh:'.$user->id;
            if (RateLimiter::tooManyAttempts($key, 1)) {
                throw ValidationException::withMessages(['collection' => __('Please wait a minute before refreshing your collection again.')]);
            }
            RateLimiter::hit($key, 60);
            $user->bgg_import_token = Str::uuid()->toString();
            $user->bgg_collection_status = BggCollectionStatus::Queued;
            $user->bgg_collection_requested_at = now();
            $user->bgg_collection_error = null;
            $user->save();
            ImportBggCollection::dispatch($user->id, $user->bgg_import_token, $user->bgg_username, now()->addMinutes(15)->getTimestamp())->afterCommit();
        }, 5);
    }
}
