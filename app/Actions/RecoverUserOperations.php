<?php

namespace App\Actions;

use App\Models\AdminAuditLog;
use App\Models\BggCollectionStatus;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

class RecoverUserOperations
{
    public function __construct(private ManageBggCollection $collections, private BoardGameGeek $bgg) {}

    public function recoverImport(User $admin, int $userId, string $operation, string $reason): void
    {
        Gate::forUser($admin)->authorize('administer-support');
        $data = Validator::make(['operation' => $operation, 'reason' => trim($reason)], [
            'operation' => ['required', 'in:reset,retry'],
            'reason' => ['required', 'string', 'min:5', 'max:500'],
        ])->validate();
        DB::transaction(function () use ($admin, $userId, $data): void {
            $user = User::query()->lockForUpdate()->findOrFail($userId);
            $before = $user->bgg_collection_status->value;
            if ($data['operation'] === 'reset' && ! in_array($user->bgg_collection_status, [BggCollectionStatus::Queued, BggCollectionStatus::Processing, BggCollectionStatus::Waiting, BggCollectionStatus::Failed], true)) {
                throw ValidationException::withMessages(['recovery' => __('There is no unfinished import to reset.')]);
            }
            $user->bgg_import_token = null;
            $user->bgg_collection_requested_at = null;
            $user->bgg_collection_error = null;
            $user->bgg_collection_status = $user->bgg_collection_synced_at === null ? BggCollectionStatus::NotImported : BggCollectionStatus::Ready;
            $user->save();
            if ($data['operation'] === 'retry') {
                $this->collections->refresh($user, $this->bgg);
                $user->refresh();
            }
            AdminAuditLog::query()->create(['actor_id' => $admin->id, 'user_id' => $user->id,
                'action' => 'import_'.$data['operation'], 'reason' => $data['reason'],
                'details' => ['before' => $before, 'after' => $user->bgg_collection_status->value]]);
        }, 5);
    }
}
