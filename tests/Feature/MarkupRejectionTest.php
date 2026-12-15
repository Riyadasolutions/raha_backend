<?php

namespace Tests\Feature;

use App\Http\Middleware\RejectMarkup;
use App\Models\User;
use Tests\TestCase;

/** Names take letters and spaces only; free text never stores HTML/script markup. */
class MarkupRejectionTest extends TestCase
{
    private function register(string $first, string $family = 'العمر')
    {
        return $this->postJson('/api/v1/auth/beneficiary/register', ['email' => 'family@example.com', 'firstName' => $first, 'familyName' => $family, 'idType' => 'هوية وطنية', 'idNumber' => '1000000008', 'password' => 'Xk9#mQ2vLp7!']);
    }

    public function test_a_name_with_code_or_a_formula_is_refused_and_no_account_is_created(): void
    {
        foreach (['<img src=x onerror="alert(1)">', '=HYPERLINK("http://x","a")', 'سلمى123', 'Sal<b>ma', '+cmd|calc'] as $bad) {
            $this->register($bad)->assertStatus(422);
        }
        $this->register('سلمى', '<script>alert(1)</script>')->assertStatus(422);
        $this->assertFalse(User::query()->where('national_id', '1000000008')->exists());
    }

    public function test_a_name_with_a_dash_or_apostrophe_is_refused(): void
    {
        foreach (['Anne-Marie', "O'Neil", 'محمد-علي', 'سلمى_'] as $bad) {
            $this->register($bad)->assertStatus(422);
        }
        $this->assertFalse(User::query()->where('national_id', '1000000008')->exists());
    }

    public function test_names_in_any_script_with_spaces_are_accepted(): void
    {
        $this->register('Anne Marie', 'عبد الرحمن')->assertCreated();
    }

    public function test_markup_in_free_text_is_refused_on_any_write_and_nothing_is_saved(): void
    {
        $this->asRole('beneficiary');
        $before = \Modules\Cases\Models\RahaCase::count();
        $this->postJson('/api/v1/portal/requests', ['serviceId' => 'SRV-001', 'description' => '<script>alert(1)</script>', 'requestFor' => 'self', 'patient' => ['fullName' => 'x']])
            ->assertStatus(422)->assertJsonPath('message', RejectMarkup::MESSAGE);
        $this->assertSame($before, \Modules\Cases\Models\RahaCase::count());
        $this->asRole('manager')->putJson('/api/v1/auth/password', ['current' => 'demo1234', 'next' => '<b>x</b>'])->assertStatus(422); // password rule, not markup: passwords are exempt
    }

    public function test_the_markup_detector_flags_tags_and_javascript_urls_but_not_ordinary_text(): void
    {
        foreach (['<script>x</script>', '<img src=x onerror=1>', '</div>', '<!-- x -->', ' < a href', 'javascript:alert(1)',
            '&lt;img src=x onerror=alert(1)&gt;', '&#60;script&#62;', '&amp;lt;b&amp;gt;', 'x" onmouseover="alert(1)', "x' style='color:red",
            '=HYPERLINK("http://x","a")', '@SUM(1+1)', '+cmd|calc', '-cmd(1)'] as $bad) {
            $this->assertTrue(RejectMarkup::looksLikeMarkup($bad), $bad);
        }
        foreach (['ضغط الدم < 90 و السكر > 200', 'a < 5', 'نص عادي', '5<6', 'يوم 1 > يوم 2', "Fred's & Sons", '+966501234567', '-5 درجات', 'condition=stable', 'سكر 120 و ضغط 80/120', 'قال "تمام" وخرج'] as $ok) {
            $this->assertFalse(RejectMarkup::looksLikeMarkup($ok), $ok);
        }
    }

    public function test_passwords_are_not_inspected_for_markup(): void
    {
        $this->asRole('manager');
        $r = $this->putJson('/api/v1/auth/password', ['current' => 'demo1234', 'next' => 'Xk9#<b>mQ2vLp7!']);
        $this->assertNotSame(RejectMarkup::MESSAGE, $r->json('message'));
    }
}
