<?php

namespace App\Console\Commands;

use App\Audit\AuditLogger;
use App\Models\User;
use App\Models\UserSetupToken;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

#[Signature('hr:user:deactivate {email : Email of the account to deactivate}')]
#[Description('Deactivate a staff account, revoke its setup links and end its sessions')]
class DeactivateUser extends Command
{
    /**
     * Execute the console command.
     */
    public function handle(AuditLogger $audit): int
    {
        $user = User::query()->where('email', Str::lower(trim((string) $this->argument('email'))))->first();

        if ($user === null) {
            $this->error('No account uses that email.');

            return self::FAILURE;
        }

        if (! $user->is_active) {
            $this->info('That account is already deactivated.');

            return self::SUCCESS;
        }

        DB::transaction(function () use ($user): void {
            $user->forceFill(['is_active' => false])->save();

            UserSetupToken::query()
                ->whereBelongsTo($user)
                ->whereNull('used_at')
                ->whereNull('revoked_at')
                ->update(['revoked_at' => now()]);

            DB::table('sessions')->where('user_id', $user->id)->delete();
        });

        $audit->record('user_deactivated', null, 'user', $user->id);
        $this->info("Deactivated {$user->email}. Their sessions have ended.");

        return self::SUCCESS;
    }
}
