<?php

namespace App\Console\Commands;

use App\Audit\AuditLogger;
use App\Auth\Role;
use App\Auth\SetupLinks;
use App\Models\User;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

#[Signature('hr:user:create {email : Work email address} {--name= : Full name} {--role= : Role, e.g. employee}')]
#[Description('Create a staff account and print its one-time setup link')]
class CreateUser extends Command
{
    /**
     * Execute the console command.
     */
    public function handle(SetupLinks $setupLinks, AuditLogger $audit): int
    {
        $input = [
            'email' => Str::lower(trim((string) $this->argument('email'))),
            'name' => trim((string) $this->option('name')),
            'role' => (string) $this->option('role'),
        ];

        $validator = Validator::make($input, [
            'email' => ['required', 'email', 'max:255', Rule::unique('users', 'email')],
            'name' => ['required', 'string', 'max:255'],
            'role' => ['required', Rule::enum(Role::class)->except([Role::MachineService])],
        ]);

        if ($validator->fails()) {
            foreach ($validator->errors()->all() as $message) {
                $this->error($message);
            }

            $this->line('Roles: '.collect(Role::cases())->reject(fn (Role $role): bool => $role->isMachine())->map->value->implode(', '));

            return self::FAILURE;
        }

        $role = Role::from($input['role']);
        $user = User::create(['name' => $input['name'], 'email' => $input['email'], 'role' => $role, 'is_active' => true]);

        $audit->record('user_created', null, 'user', $user->id, after: ['email' => $user->email, 'role' => $role->value]);
        $link = $setupLinks->issue($user);

        $this->info("Created {$role->label()} account for {$user->email}.");
        $this->line('Give this one-time setup link to the person through a trusted channel. It expires in '.config('hr.auth.setup_link_hours').' hours:');
        $this->line($link);

        return self::SUCCESS;
    }
}
