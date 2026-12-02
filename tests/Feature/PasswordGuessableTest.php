<?php

namespace Tests\Feature;

use App\Support\Security\SecurityPolicy;
use Tests\TestCase;

/** "preventCommonPasswords" must refuse guessable passwords that only look complex, not just an exact list. */
class PasswordGuessableTest extends TestCase
{
    public function test_disguised_common_passwords_are_guessable(): void
    {
        foreach (['P@ssw0rd1234', 'Admin@123456', 'Raha@1234567', 'Password123!', 'Welc0me#2026x', 'Qwerty#12345x', 'Aaaaaaa#1234'] as $pw) {
            $this->assertTrue(SecurityPolicy::guessable($pw), $pw);
            $this->assertFalse(SecurityPolicy::passwordValid($pw), "$pw passes the policy");
        }
    }

    public function test_the_accounts_own_username_and_name_are_refused(): void
    {
        $this->assertTrue(SecurityPolicy::guessable('Medical#Zq77x!', ['medical']));
        $this->assertTrue(SecurityPolicy::guessable('Noura#Zq77x!', ['د. Noura القحطاني']));
        $this->assertFalse(SecurityPolicy::guessable('Zr#8wLq!Nt4$', ['medical', 'د. نورة القحطاني']));
    }

    public function test_strong_unrelated_passwords_still_pass(): void
    {
        foreach (['Xk9#mQ2vLp7!', 'Zr#8wLq!Nt4$', 'Very$trongPass1'] as $pw) {
            $this->assertFalse(SecurityPolicy::guessable($pw), $pw);
            $this->assertTrue(SecurityPolicy::passwordValid($pw), $pw);
        }
    }

    public function test_the_server_refuses_them_on_password_change_and_accepts_a_strong_one(): void
    {
        $this->asRole('auditor');
        foreach (['P@ssw0rd1234', 'Admin@123456', 'Raha@1234567', 'Password123!', 'Auditor#Zq77x!'] as $pw) {
            $this->putJson('/api/v1/auth/password', ['current' => 'demo1234', 'next' => $pw])->assertStatus(422);
        }
        $this->putJson('/api/v1/auth/password', ['current' => 'demo1234', 'next' => 'Xk9#mQ2vLp7!'])->assertOk();
    }
}
