<?php

namespace App\Jobs;

use App\Actions\BoardGameGeek;
use App\Models\BggCollectionStatus;
use App\Models\Game;
use App\Models\User;
use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Throwable;

class ImportBggCollection implements ShouldQueue
{
    use Queueable;

    public int $timeout = 60;

    public function __construct(public int $userId, public string $token, public string $username, public int $expiresAt) {}

    public function retryUntil(): DateTimeInterface
    {
        return CarbonImmutable::createFromTimestamp($this->expiresAt);
    }

    public function handle(BoardGameGeek $bgg): void
    {
        if (! $this->currentImport()->exists()) {
            return;
        }
        if (now()->getTimestamp() >= $this->expiresAt) {
            $this->failed();

            return;
        }
        $this->currentImport()->update(['bgg_collection_status' => BggCollectionStatus::Processing, 'bgg_collection_error' => null]);
        try {
            $games = $bgg->collection($this->username);
        } catch (ValidationException $exception) {
            if (isset($exception->errors()['bggUsername'])) {
                $this->currentImport()->update(['bgg_collection_status' => BggCollectionStatus::Failed, 'bgg_collection_error' => __('BGG could not find that public collection. Check the username and try again.')]);

                return;
            }
            $this->wait(__('BGG is temporarily unavailable. We will retry automatically.'));

            return;
        }
        if ($games === null) {
            $this->wait(__('BGG is preparing your collection. We will retry automatically.'));

            return;
        }
        DB::transaction(function () use ($games): void {
            $user = $this->currentImport()->lockForUpdate()->first();
            if ($user === null) {
                return;
            }
            foreach (array_chunk($games, 100) as $chunk) {
                Game::query()->upsert($chunk, ['bgg_id'], ['bgg_id']);
            }
            $ids = Game::query()->whereIn('bgg_id', array_column($games, 'bgg_id'))->pluck('id')->all();
            $manualIds = $user->collectionGames()->wherePivot('manually_owned', true)->pluck('games.id')->all();
            $user->collectionGames()->sync([...$ids, ...$manualIds]);
            $user->bgg_collection_status = BggCollectionStatus::Ready;
            $user->bgg_collection_synced_at = now();
            $user->bgg_collection_error = null;
            $user->save();
        }, 5);
    }

    public function failed(?Throwable $exception = null): void
    {
        $this->currentImport()->update(['bgg_collection_status' => BggCollectionStatus::Failed,
            'bgg_collection_error' => __('The import could not finish. Your last successful collection is unchanged. Please try again.')]);
    }

    private function wait(string $message): void
    {
        $this->currentImport()->update(['bgg_collection_status' => BggCollectionStatus::Waiting, 'bgg_collection_error' => $message]);
        $this->release(30);
    }

    /** @return Builder<User> */
    private function currentImport(): Builder
    {
        return User::query()->whereKey($this->userId)->where('bgg_import_token', $this->token)
            ->where('bgg_username', $this->username)->whereIn('bgg_collection_status', [BggCollectionStatus::Queued, BggCollectionStatus::Processing, BggCollectionStatus::Waiting]);
    }
}
