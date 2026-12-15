<?php

namespace Modules\Auth\Tests\Feature;

use App\Models\User;
use Tests\TestCase;

/** RAHA-152: the beneficiary sign-up applies the policy's "no common / guessable passwords" rule like the staff password change. */
class BeneficiaryCommonPasswordTest extends TestCase
{
    private const MESSAGE = 'كلمة المرور لا تحقق سياسة الأمان: ليست كلمة مرور شائعة أو سهلة التخمين';

    private function register(string $password, string $id = '1000000008')
    {
        return $this->postJson('/api/v1/auth/beneficiary/register', ['email' => 'family@example.com', 'firstName' => 'تجربة', 'familyName' => 'كلمة', 'idType' => 'هوية وطنية', 'idNumber' => $id, 'password' => $password]);
    }

    public function test_common_and_guessable_passwords_are_refused_and_no_account_is_created(): void
    {
        foreach (['P@ssw0rd1234', 'Admin@123456', 'Raha@1234567', 'Password123!', 'Raha#Welcome2026'] as $pw) {
            $this->register($pw)->assertStatus(422)->assertJsonPath('message', self::MESSAGE);
        }
        $this->assertFalse(User::query()->where('national_id', '1000000008')->exists());
    }

    public function test_a_password_built_from_the_id_number_is_refused(): void
    {
        $this->register('Id#1000000008x')->assertStatus(422)->assertJsonPath('message', self::MESSAGE);
    }

    public function test_a_strong_password_still_registers_and_can_be_changed_to_another_strong_one(): void
    {
        $token = $this->register('Xk9#mQ2vLp7!')->assertCreated()->json('token');
        $this->withToken($token)->putJson('/api/v1/auth/password', ['current' => 'Xk9#mQ2vLp7!', 'next' => 'Raha@1234567'])->assertStatus(422)->assertJsonPath('message', self::MESSAGE);
        $this->withToken($token)->putJson('/api/v1/auth/password', ['current' => 'Xk9#mQ2vLp7!', 'next' => 'Zr#8wLq!Nt4$'])->assertOk();
    }
}
