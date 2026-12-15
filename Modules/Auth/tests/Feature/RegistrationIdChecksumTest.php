<?php

namespace Modules\Auth\Tests\Feature;

use App\Models\User;
use App\Support\SaudiId;
use Tests\TestCase;

/** A national ID / iqama must pass its check digit before any account is created. */
class RegistrationIdChecksumTest extends TestCase
{
    private function register(string $type, string $id)
    {
        return $this->postJson('/api/v1/auth/beneficiary/register', ['email' => 'family@example.com', 'firstName' => 'تجربة', 'familyName' => 'هوية', 'idType' => $type, 'idNumber' => $id, 'password' => 'Xk9#mQ2vLp7!']);
    }

    public function test_checksum_algorithm_known_values(): void
    {
        $this->assertTrue(SaudiId::checksumOk('1000000008'));
        $this->assertTrue(SaudiId::checksumOk('1122334459'));
        $this->assertTrue(SaudiId::checksumOk('2000000006'));
        foreach (['1234567890', '1234567891', '1000000001', '3000000008', '100000000', '10000000080', 'abcdefghij'] as $bad) {
            $this->assertFalse(SaudiId::checksumOk($bad), $bad);
        }
    }

    public function test_a_national_id_with_a_wrong_check_digit_creates_no_account(): void
    {
        foreach (['1234567890', '1234567891'] as $bad) {
            $this->register('هوية وطنية', $bad)->assertStatus(422)->assertJsonPath('message', 'رقم الهوية الوطنية غير صحيح. تحقق من الرقم وأعد إدخاله.');
            $this->assertFalse(User::query()->where('national_id', $bad)->exists(), "$bad was registered");
        }
    }

    public function test_an_iqama_with_a_wrong_check_digit_is_refused_and_a_valid_one_is_accepted(): void
    {
        $this->register('إقامة', '2000000001')->assertStatus(422)->assertJsonPath('message', 'رقم الإقامة غير صحيح. تحقق من الرقم وأعد إدخاله.');
        $this->register('إقامة', '2000000006')->assertCreated();
    }

    public function test_the_format_rule_still_comes_first_and_a_valid_id_registers(): void
    {
        $this->register('هوية وطنية', '2000000006')->assertStatus(422); // starts with 2: not a national id
        $this->register('هوية وطنية', '1000000008')->assertCreated();
    }

    public function test_types_without_a_check_digit_are_unaffected(): void
    {
        $this->register('جواز سفر', 'A1234567')->assertCreated();
    }
}
