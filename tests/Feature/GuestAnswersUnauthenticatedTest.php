<?php

namespace Tests\Feature;

use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** RAHA-156: a call with no valid token answers 401 UNAUTHENTICATED whatever its Accept header says. */
class GuestAnswersUnauthenticatedTest extends TestCase
{
    /** @return array<string, array{0: string}> */
    public static function addresses(): array
    {
        return [
            'me' => ['/api/v1/auth/me'],
            'cases' => ['/api/v1/cases'],
            'notifications' => ['/api/v1/notifications'],
            'requestable services' => ['/api/v1/services/requestable'],
            'notification preferences' => ['/api/v1/auth/notification-preferences'],
        ];
    }

    #[DataProvider('addresses')]
    public function test_no_token_answers_401_for_any_accept_header(string $url): void
    {
        foreach ([null, 'text/html', '*/*', 'application/json'] as $accept) {
            $headers = $accept === null ? [] : ['Accept' => $accept];
            $r = $this->withHeaders($headers)->get($url);
            $r->assertStatus(401);
            $this->assertSame('UNAUTHENTICATED', $r->json('code'), "Accept: ".($accept ?? '(none)'));
        }
    }

    public function test_a_made_up_token_also_answers_401_without_accept(): void
    {
        $this->withHeaders(['Authorization' => 'Bearer not-a-real-token'])->get('/api/v1/auth/me')->assertStatus(401);
    }

    public function test_health_stays_open(): void
    {
        $this->get('/api/v1/health')->assertOk();
    }
}
