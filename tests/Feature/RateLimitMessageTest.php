<?php

namespace Tests\Feature;

use Tests\TestCase;

/** The sign-in rate limit answers with a message that says how long to wait, not the framework's English text. */
class RateLimitMessageTest extends TestCase
{
    public function test_too_many_sign_ins_answer_429_with_an_arabic_message_and_the_wait_in_seconds(): void
    {
        $limit = (int) env('RAHA_AUTH_RATE_LIMIT', 20);
        for ($i = 0; $i < $limit; $i++) {
            $this->postJson('/api/v1/auth/login', ['identity' => 'nobody'.$i, 'password' => 'x'])->assertStatus(401);
        }
        $r = $this->postJson('/api/v1/auth/login', ['identity' => 'nobody', 'password' => 'x'])->assertStatus(429);
        $r->assertJsonPath('code', 'TOO_MANY_REQUESTS');
        $this->assertStringContainsString('محاولات كثيرة', $r->json('message'));
        $this->assertStringNotContainsString('Too Many', $r->json('message'));
        $this->assertGreaterThanOrEqual(1, $r->json('retryAfter'));
        $this->assertLessThanOrEqual(60, $r->json('retryAfter'));
        $this->assertNotNull($r->headers->get('Retry-After'));
    }
}
