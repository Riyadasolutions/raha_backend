<?php

namespace Tests\Feature;

use App\Models\User;
use App\Support\Security\SecurityPolicy;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/** Backend fix list v3, items 1, 17 and 18: demo accounts must be able to sign in, and can be repaired on a UAT database. */
class DemoAccountsTest extends TestCase
{
    public function test_every_seeded_demo_account_comes_out_with_a_valid_non_expired_password(): void
    {
        foreach (User::query()->whereIn('account_type', ['STAFF', 'PROVIDER'])->get() as $u) {
            $this->assertFalse(SecurityPolicy::passwordStatus($u)['expired'], "{$u->username} password must not be expired in a fresh seed");
            $this->assertFalse((bool) $u->must_change_password, "{$u->username} must not be forced to change the password");
        }
    }

    public function test_a_patient_relations_demo_account_exists_and_can_sign_in(): void
    {
        $this->assertTrue(User::query()->where('username', 'relations')->exists());
        $this->postJson('/api/v1/auth/login', ['identity' => 'relations', 'password' => raha('users.demoPassword'), 'type' => 'staff'])->assertOk()->assertJsonStructure(['token', 'me']);
    }

    public function test_repair_command_fixes_expired_demo_accounts_and_refuses_without_force(): void
    {
        User::query()->whereIn('username', ['auditor', 'social'])->update([
            'password' => Hash::make('something-else'), 'must_change_password' => true, 'password_changed_at' => now()->subDays(200), 'failed_attempts' => 5, 'locked_at' => now(),
        ]);
        $this->artisan('raha:demo-accounts')->assertFailed();
        $this->assertTrue((bool) User::query()->where('username', 'auditor')->value('must_change_password'), 'nothing changed without --force');

        $this->artisan('raha:demo-accounts', ['--force' => true, '--only' => 'auditor,social'])->assertSuccessful();
        foreach (['auditor', 'social'] as $name) {
            $u = User::query()->where('username', $name)->firstOrFail();
            $this->assertTrue(Hash::check(raha('users.demoPassword'), $u->password));
            $this->assertFalse((bool) $u->must_change_password);
            $this->assertFalse(SecurityPolicy::passwordStatus($u)['expired']);
            $this->assertFalse($u->isLocked());
            $this->postJson('/api/v1/auth/login', ['identity' => $name, 'password' => raha('users.demoPassword'), 'type' => 'staff'])->assertOk();
        }
    }

    public function test_repair_command_creates_a_missing_demo_account_only_on_request(): void
    {
        DB::table('role_user')->where('user_id', 'u8')->delete();
        DB::table('users')->where('username', 'relations')->delete();
        $this->artisan('raha:demo-accounts', ['--force' => true, '--only' => 'relations'])->assertSuccessful();
        $this->assertFalse(User::query()->where('username', 'relations')->exists(), 'not created without --create-missing');
        $this->artisan('raha:demo-accounts', ['--force' => true, '--only' => 'relations', '--create-missing' => true])->assertSuccessful();
        $this->assertTrue(User::query()->where('username', 'relations')->exists());
        $this->postJson('/api/v1/auth/login', ['identity' => 'relations', 'password' => raha('users.demoPassword'), 'type' => 'staff'])->assertOk();
    }

    public function test_the_repair_command_never_touches_users_outside_the_seed(): void
    {
        $other = User::query()->where('account_type', 'BENEFICIARY')->first();
        $hash = $other->password;
        $this->artisan('raha:demo-accounts', ['--force' => true])->assertSuccessful();
        $this->assertSame($hash, $other->fresh()->password);
    }

    /** One name per role everywhere: users, /auth/me and the audit log all use the role catalogue spelling. */
    public function test_every_staff_account_shows_its_role_under_the_catalogue_name(): void
    {
        foreach (User::query()->whereIn('account_type', ['STAFF', 'PROVIDER'])->with('roles')->get() as $u) {
            $this->assertSame($u->roles->pluck('name_ar')->implode('، '), $u->role_label, "{$u->username} role label differs from its role name");
        }
        $this->assertSame('المدقق', $this->asRole('auditor')->getJson('/api/v1/auth/me')->json('user.roleLabel'));
        $this->asRole('admin');
        $roles = collect(\DB::table('audit_logs')->distinct()->pluck('role'))->filter();
        $known = collect(\DB::table('roles')->pluck('name_ar'))->push('المستفيد', 'النظام');
        $this->assertSame([], $roles->reject(fn ($r) => $known->contains($r))->values()->all(), 'audit log uses a role spelling outside the catalogue');
    }
}
