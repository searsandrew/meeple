<?php

namespace Database\Seeders;

use App\Models\AdminAuditLog;
use App\Models\Game;
use App\Models\SupportRequest;
use App\Models\SupportRequestStatus;
use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use LogicException;

class SupportDemoSeeder extends Seeder
{
    public function run(): void
    {
        if (! app()->environment(['local', 'testing'])) {
            throw new LogicException('Support demo data may only be created locally or in tests.');
        }

        DB::transaction(function (): void {
            $admin = User::query()->where('is_admin', true)->whereNotNull('email_verified_at')->first();
            $examples = [
                ['name' => 'Maya Chen', 'email' => 'maya@support-demo.test', 'status' => 'waiting', 'subject' => '[Demo] My collection has been importing all morning',
                    'message' => "I started importing my games before breakfast, but it still says waiting. My saved games are there, so I have not tried anything else.\n\nCould you help me get it unstuck?",
                    'request_status' => 'new', 'minutes' => 18, 'reply' => true],
                ['name' => 'Theo Martin', 'email' => 'theo@support-demo.test', 'status' => 'failed', 'subject' => '[Demo] Collection import stopped unexpectedly',
                    'message' => 'My import stopped with an error yesterday. I checked my BGG username and it looks right. I would appreciate a fresh attempt when you have a chance.',
                    'request_status' => 'new', 'minutes' => 95, 'reply' => true],
                ['name' => 'Sam Rivera', 'email' => 'sam@support-demo.test', 'status' => 'ready', 'subject' => '[Demo] A small idea for game night reminders',
                    'message' => 'I really like the reminders. Would it be possible to choose a reminder earlier in the week? No rush — just a suggestion from our Thursday group.',
                    'request_status' => 'new', 'minutes' => 210, 'reply' => false],
                ['name' => 'Jules Bennett', 'email' => 'jules@support-demo.test', 'status' => 'ready', 'subject' => '[Demo] Collection is working again — thank you!',
                    'message' => 'My games have appeared now and everything looks right. Thanks for helping me get the import moving again.',
                    'request_status' => 'resolved', 'minutes' => 1440, 'reply' => true],
                ['name' => 'Sam Rivera', 'email' => 'sam@support-demo.test', 'status' => 'ready', 'subject' => '[Demo] Duplicate note about reminders',
                    'message' => 'I accidentally sent my reminder suggestion twice. Please feel free to close this duplicate note.',
                    'request_status' => 'dismissed', 'minutes' => 1500, 'reply' => false],
            ];

            foreach ($examples as $example) {
                $user = User::query()->where('email', $example['email'])->first();
                if ($user === null) {
                    $user = User::factory()->create([
                        'name' => $example['name'], 'email' => $example['email'], 'password' => Str::password(40),
                        'avatar_source' => 'initials', 'bgg_username' => 'meeple_demo_'.Str::before($example['email'], '@'),
                        'bgg_collection_status' => $example['status'],
                        'bgg_collection_requested_at' => now()->subHours(3), 'bgg_collection_synced_at' => now()->subDays(3),
                        'bgg_import_token' => in_array($example['status'], ['waiting', 'failed'], true) ? Str::uuid()->toString() : null,
                        'bgg_collection_error' => $example['status'] === 'failed' ? 'Demo: the import did not finish. Your saved collection is unchanged.' : null,
                    ]);
                }
                $request = SupportRequest::query()->where('user_id', $user->id)->where('subject', $example['subject'])->first();
                if ($request === null) {
                    $request = SupportRequest::factory()->for($user)->create([
                        'subject' => $example['subject'], 'message' => $example['message'], 'reply_email' => $example['reply'] ? $user->email : null,
                        'diagnostics' => ['player_code' => $user->player_code, 'collection_status' => $example['status'], 'collection_requested_at' => $user->bgg_collection_requested_at?->toIso8601String()],
                        'status' => SupportRequestStatus::from($example['request_status']), 'created_at' => now()->subMinutes($example['minutes']),
                    ]);
                    if ($example['request_status'] !== 'new') {
                        AdminAuditLog::factory()->create(['actor_id' => $admin?->id, 'user_id' => $user->id, 'support_request_id' => $request->id,
                            'action' => 'support_status_changed', 'reason' => $example['request_status'] === 'resolved'
                                ? '[Demo] Confirmed the collection is available again.' : '[Demo] Duplicate suggestion; keeping the original request open.',
                            'details' => ['before' => 'new', 'after' => $example['request_status']], 'created_at' => now()->subHours(4)]);
                    }
                }
                $game = Game::query()->firstOrCreate(['owner_id' => $user->id, 'name_key' => 'support demo game'], [
                    'name' => 'Support demo game', 'min_players' => 2, 'max_players' => 4, 'playing_time' => 45,
                ]);
                $user->collectionGames()->syncWithoutDetaching([$game->id => ['manually_owned' => true]]);
            }

            $jules = User::query()->where('email', 'jules@support-demo.test')->firstOrFail();
            $resetLog = AdminAuditLog::query()->firstOrCreate(['user_id' => $jules->id, 'action' => 'import_reset', 'reason' => '[Demo] Cleared an expired import after checking the saved collection.'], [
                'actor_id' => $admin?->id, 'details' => ['before' => 'waiting', 'after' => 'ready'],
            ]);
            if ($resetLog->wasRecentlyCreated) {
                $resetLog->created_at = now()->subHours(5);
                $resetLog->save();
            }
        });

        $this->command?->info('Support demo ready: 4 demo people, 5 requests, 2 imports to check, and sample activity. No jobs or emails were sent.');
    }
}
