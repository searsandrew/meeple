<?php

namespace App\Console\Commands;

use App\Models\AdminAuditLog;
use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class ManageSupportAdmin extends Command
{
    protected $signature = 'support:admin {email : Existing account email} {--revoke : Remove admin access}';

    protected $description = 'Grant or revoke support admin access for an existing verified account';

    public function handle(): int
    {
        return DB::transaction(function (): int {
            $user = User::query()->where('email', $this->argument('email'))->lockForUpdate()->first();
            if ($user === null) {
                $this->error('No account found with that email.');

                return self::FAILURE;
            }
            $grant = ! $this->option('revoke');
            if ($grant && ! $user->hasVerifiedEmail()) {
                $this->error('Verify the account email before granting admin access.');

                return self::FAILURE;
            }
            if ($user->is_admin !== $grant) {
                $user->is_admin = $grant;
                $user->save();
                AdminAuditLog::query()->create(['user_id' => $user->id, 'action' => $grant ? 'admin_granted' : 'admin_revoked',
                    'reason' => 'Admin access managed from Artisan.']);
            }
            $this->info($grant ? 'Support admin access granted.' : 'Support admin access revoked.');

            return self::SUCCESS;
        }, 5);
    }
}
