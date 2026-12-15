<?php

namespace Modules\Auth\Tests\Feature;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Modules\Beneficiaries\Models\Beneficiary;
use Tests\TestCase;

/** RAHA-198: no SMS service, so beneficiaries recover by email; the email is required and a family may share one address. */
class BeneficiaryEmailRecoveryTest extends TestCase
{
    private const PW = 'Str0ng#Pass1';

    private function reg(array $extra = []): \Illuminate\Testing\TestResponse
    {
        return $this->postJson('/api/v1/auth/beneficiary/register', $extra + ['firstName' => 'تجربة', 'familyName' => 'بريد', 'idType' => 'هوية وطنية', 'idNumber' => '1000000008', 'password' => self::PW]);
    }

    public function test_registration_refuses_a_missing_or_invalid_email(): void
    {
        $this->reg()->assertStatus(422)->assertJsonValidationErrors('email');
        $this->reg(['email' => ''])->assertStatus(422)->assertJsonValidationErrors('email');
        $this->reg(['email' => 'not-an-email'])->assertStatus(422)->assertJsonValidationErrors('email');
        $this->assertDatabaseMissing('users', ['national_id' => '1000000008']);
    }

    public function test_registration_stores_the_email_and_one_address_can_serve_a_whole_family(): void
    {
        $this->reg(['email' => 'son@example.com'])->assertStatus(201);
        $this->assertSame('son@example.com', Beneficiary::query()->where('national_id', '1000000008')->value('email'));
        // A second family member (different valid id) registers with the same address.
        $second = collect(range(1000000010, 1000000999))->first(fn ($n) => \App\Support\SaudiId::invalidFor('هوية وطنية', (string) $n) === false);
        $this->reg(['email' => 'son@example.com', 'idNumber' => (string) $second])->assertStatus(201);
        $this->assertSame(2, Beneficiary::query()->where('email', 'son@example.com')->count());
    }

    public function test_the_code_goes_to_the_email_on_the_id_and_recovery_works_even_when_the_email_is_shared(): void
    {
        Mail::fake();
        $a = Beneficiary::query()->where('has_portal_account', true)->orderBy('id')->firstOrFail();
        $b = Beneficiary::query()->where('id', '!=', $a->id)->firstOrFail();
        \Modules\Auth\Services\AuthService::createBeneficiaryUser($b, self::PW);
        $a->update(['email' => 'family@example.com']);
        $b->update(['email' => 'family@example.com']);

        $res = $this->postJson('/api/v1/auth/beneficiary/forgot-password', ['nationalId' => $a->national_id])->assertOk();
        $code = $res->json('debug');
        $this->assertMatchesRegularExpression('/^\d{6}$/', (string) $code);
        // Looked up by national id: only the requested beneficiary has a code.
        $this->assertSame(1, DB::table('otp_codes')->where('purpose', 'password_reset')->count());
        $this->assertSame('u-'.$a->id, DB::table('otp_codes')->where('purpose', 'password_reset')->value('user_id'));

        $this->postJson('/api/v1/auth/beneficiary/reset-password', ['nationalId' => $a->national_id, 'code' => $code, 'password' => 'Zq7!vLm29x', 'password_confirmation' => 'Zq7!vLm29x'])->assertOk();
        $this->postJson('/api/v1/auth/beneficiary/login', ['nationalId' => $a->national_id, 'password' => 'Zq7!vLm29x'])->assertOk();
    }

    public function test_a_wrong_code_is_refused_and_many_wrong_tries_lock_the_code(): void
    {
        $b = Beneficiary::query()->where('has_portal_account', true)->firstOrFail();
        $b->update(['email' => 'x@example.com']);
        $code = $this->postJson('/api/v1/auth/beneficiary/forgot-password', ['nationalId' => $b->national_id])->json('debug');
        $wrong = $code === '111111' ? '222222' : '111111';
        $body = fn (string $c) => ['nationalId' => $b->national_id, 'code' => $c, 'password' => 'Zq7!vLm29x', 'password_confirmation' => 'Zq7!vLm29x'];
        for ($i = 0; $i < (int) config('raha.otp.max_attempts'); $i++) {
            $this->postJson('/api/v1/auth/beneficiary/reset-password', $body($wrong))->assertStatus(422);
        }
        $this->postJson('/api/v1/auth/beneficiary/reset-password', $body($code))->assertStatus(422); // locked even with the right code
    }

    public function test_no_code_is_sent_for_a_beneficiary_without_an_email_and_the_answer_stays_neutral(): void
    {
        $b = Beneficiary::query()->where('has_portal_account', true)->firstOrFail();
        $b->update(['email' => '']);
        $this->postJson('/api/v1/auth/beneficiary/forgot-password', ['nationalId' => $b->national_id])->assertOk()->assertJsonMissingPath('debug');
        $this->assertSame(0, DB::table('otp_codes')->where('purpose', 'password_reset')->count());
    }

    public function test_me_tells_a_beneficiary_without_an_email_to_add_one_and_the_profile_requires_it(): void
    {
        $b = Beneficiary::query()->findOrFail('BEN-0001');
        $b->update(['email' => '']);
        $this->asRole('beneficiary')->getJson('/api/v1/auth/me')->assertOk()->assertJsonPath('needsEmail', true);
        $profile = ['firstName' => $b->first_name, 'familyName' => $b->family_name, 'email' => ''];
        $this->asRole('beneficiary')->putJson('/api/v1/me/profile', $profile)->assertStatus(422)->assertJsonValidationErrors('email');
        $this->asRole('beneficiary')->putJson('/api/v1/me/profile', ['email' => 'me@example.com'] + $profile)->assertOk();
        $this->asRole('beneficiary')->getJson('/api/v1/auth/me')->assertJsonPath('needsEmail', false);
    }

    public function test_staff_must_give_an_email_when_adding_or_editing_a_beneficiary(): void
    {
        $new = ['firstName' => 'أ', 'fatherName' => 'ب', 'familyName' => 'ج', 'nationalId' => '1000000008', 'mobile' => '0555555555', 'city' => 'الرياض'];
        $this->asRole('admin')->postJson('/api/v1/beneficiaries', $new)->assertStatus(422)->assertJsonValidationErrors('email');
        $id = $this->asRole('admin')->postJson('/api/v1/beneficiaries', $new + ['email' => 'dad@example.com'])->assertCreated()->json('data.id');
        $this->asRole('admin')->putJson("/api/v1/beneficiaries/{$id}", ['email' => ''])->assertStatus(422)->assertJsonValidationErrors('email');
        $this->asRole('admin')->putJson("/api/v1/beneficiaries/{$id}", ['email' => 'new@example.com'])->assertOk();
    }

    public function test_staff_can_set_a_temporary_password_as_the_fallback(): void
    {
        $b = Beneficiary::query()->findOrFail('BEN-0001');
        $this->asRole('admin')->postJson("/api/v1/beneficiaries/{$b->id}/password", ['password' => 'weak'])->assertStatus(422);
        $this->asRole('admin')->postJson("/api/v1/beneficiaries/{$b->id}/password", ['password' => 'Temp#Pass123'])->assertOk();
        $login = $this->postJson('/api/v1/auth/beneficiary/login', ['nationalId' => $b->national_id, 'password' => 'Temp#Pass123'])->assertOk();
        $login->assertJsonPath('me.accountState', 'mustChange');
    }

    public function test_only_staff_who_can_edit_beneficiaries_may_set_the_password(): void
    {
        $this->asRole('auditor')->postJson('/api/v1/beneficiaries/BEN-0001/password', ['password' => 'Temp#Pass123'])->assertForbidden();
        $this->asRole('beneficiary')->postJson('/api/v1/beneficiaries/BEN-0001/password', ['password' => 'Temp#Pass123'])->assertForbidden();
    }

    public function test_staff_and_provider_accounts_cannot_be_created_or_saved_without_an_email(): void
    {
        $draft = ['name' => 'موظف تجربة', 'username' => 'trial.user', 'mobile' => '0555555551', 'department' => 'قسم', 'roleIds' => ['auditor'], 'password' => 'Zq7!vLm29xAA'];
        $this->asRole('admin')->postJson('/api/v1/users', $draft)->assertStatus(422)->assertJsonValidationErrors('email');
        $this->asRole('admin')->postJson('/api/v1/users', ['email' => ''] + $draft)->assertStatus(422)->assertJsonValidationErrors('email');
        $this->asRole('admin')->putJson('/api/v1/users/u2', ['email' => ''] + $draft)->assertStatus(422)->assertJsonValidationErrors('email');
    }
}
