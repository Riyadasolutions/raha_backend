<?php

namespace App\Console\Commands;

use App\Models\User;
use App\Support\Raha;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

/**
 * Repairs the SEEDED demo accounts of a demo/UAT database (never real users): resets the demo password, clears "must change password",
 * restarts the password age (so the 90-day expiry is not hit), unlocks and re-activates. With --create-missing it adds demo accounts that
 * the seed defines but the database lacks (for example the patient-relations user). Only usernames listed in the seed are touched.
 *
 *   php artisan raha:demo-accounts --force                 repair existing demo accounts
 *   php artisan raha:demo-accounts --force --create-missing
 *   php artisan raha:demo-accounts --only=auditor,social --force
 *
 * It refuses to run without --force, because it sets a known password. Do not use it on a database with real accounts.
 */
class RepairDemoAccounts extends Command
{
    protected $signature = 'raha:demo-accounts {--force : Confirm this is a demo/UAT database} {--create-missing : Add seeded demo accounts that do not exist} {--only= : Comma-separated usernames}';

    protected $description = 'Repair the seeded demo accounts (password, expiry, lock) of a demo/UAT database';

    public function handle(): int
    {
        if (! $this->option('force')) {
            $this->error('Refused: this sets the known demo password on the seeded demo accounts. Re-run with --force only on a demo/UAT database.');

            return self::FAILURE;
        }
        $seed = collect(Raha::get('users.staffUsers'));
        if ($only = array_filter(array_map('trim', explode(',', (string) $this->option('only'))))) {
            $seed = $seed->whereIn('username', $only);
        }
        $hash = Hash::make(Raha::get('users.demoPassword'));
        $changed = [];
        foreach ($seed as $u) {
            $user = User::query()->where('username', $u['username'])->first();
            if (! $user) {
                if (! $this->option('create-missing')) {
                    $this->warn("missing: {$u['username']} (use --create-missing to add it)");

                    continue;
                }
                $this->create($u, $hash);
                $changed[] = "{$u['username']} (created)";

                continue;
            }
            $user->forceFill([
                'password' => $hash, 'must_change_password' => false, 'password_changed_at' => now(), 'failed_attempts' => 0, 'locked_at' => null, 'locked_until' => null,
                'active' => true, 'suspended' => false,
            ])->save();
            $changed[] = $u['username'];
        }
        $this->info(count($changed).' demo account(s) repaired: '.implode(', ', $changed));

        return self::SUCCESS;
    }

    private function create(array $u, string $hash): void
    {
        DB::transaction(function () use ($u, $hash) {
            DB::table('users')->insert([
                'id' => $u['id'], 'account_type' => ! empty($u['providerId']) ? 'PROVIDER' : 'STAFF', 'name' => $u['name'], 'role' => $u['role'],
                'role_label' => $u['roleLabel'], 'department' => $u['department'], 'initials' => $u['initials'], 'provider_id' => $u['providerId'] ?? null,
                'username' => $u['username'], 'email' => $u['email'], 'mobile' => $u['mobile'], 'job_title' => $u['jobTitle'], 'password' => $hash,
                'password_history' => '[]', 'active' => true, 'suspended' => false, 'failed_attempts' => 0, 'must_change_password' => false,
                'password_changed_at' => now(), 'mfa_enabled' => false, 'created_at' => now(), 'updated_at' => now(),
            ]);
            foreach ($u['roleIds'] as $i => $roleId) {
                if (DB::table('roles')->where('id', $roleId)->exists()) {
                    DB::table('role_user')->insert(['user_id' => $u['id'], 'role_id' => $roleId, 'position' => $i]);
                }
            }
        });
    }
}
