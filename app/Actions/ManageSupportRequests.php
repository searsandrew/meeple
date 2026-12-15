<?php

namespace App\Actions;

use App\Models\AdminAuditLog;
use App\Models\SupportRequest;
use App\Models\SupportRequestStatus;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class ManageSupportRequests
{
    public function submit(User $user, string $subject, string $message, string $replyEmail, bool $includeDiagnostics): void
    {
        $data = Validator::make(['subject' => trim($subject), 'message' => trim($message), 'reply_email' => trim($replyEmail) ?: null], [
            'subject' => ['required', 'string', 'max:150'],
            'message' => ['required', 'string', 'min:10', 'max:5000'],
            'reply_email' => ['nullable', 'email', 'max:254'],
        ])->validate();
        $key = 'support-submit:'.$user->id;
        if (RateLimiter::tooManyAttempts($key, 5)) {
            throw ValidationException::withMessages(['message' => __('You have sent several requests. Please wait an hour before sending another.')]);
        }
        RateLimiter::hit($key, 3600);
        $request = new SupportRequest($data);
        $request->user()->associate($user);
        if ($includeDiagnostics) {
            $user->refresh();
            $request->diagnostics = ['player_code' => $user->player_code, 'collection_status' => $user->bgg_collection_status->value,
                'collection_requested_at' => $user->bgg_collection_requested_at?->toIso8601String()];
        }
        $request->save();
    }

    public function changeStatus(User $admin, int $requestId, string $status, string $reason): void
    {
        Gate::forUser($admin)->authorize('administer-support');
        $data = Validator::make(['status' => $status, 'reason' => trim($reason)], [
            'status' => ['required', Rule::enum(SupportRequestStatus::class)],
            'reason' => ['required', 'string', 'min:5', 'max:500'],
        ])->validate();
        DB::transaction(function () use ($admin, $requestId, $data): void {
            $request = SupportRequest::query()->lockForUpdate()->findOrFail($requestId);
            $before = $request->status->value;
            if ($before === $data['status']) {
                return;
            }
            $request->status = SupportRequestStatus::from($data['status']);
            $request->save();
            AdminAuditLog::query()->create(['actor_id' => $admin->id, 'user_id' => $request->user_id,
                'support_request_id' => $request->id, 'action' => 'support_status_changed', 'reason' => $data['reason'],
                'details' => ['before' => $before, 'after' => $data['status']]]);
        }, 5);
    }
}
