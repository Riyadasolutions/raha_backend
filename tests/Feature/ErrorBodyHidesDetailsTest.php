<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\Route;
use Tests\TestCase;

/** RAHA-155: an API error never shows the exception class, file, line or stack trace, even with APP_DEBUG on. */
class ErrorBodyHidesDetailsTest extends TestCase
{
    public function test_a_server_error_answers_a_short_message_only_even_in_debug_mode(): void
    {
        config(['app.debug' => true]);
        Route::get('/api/v1/_boom', fn () => throw new \RuntimeException('secret detail /var/www/raha'));

        $r = $this->getJson('/api/v1/_boom')->assertStatus(500);
        $this->assertSame(['message'], array_keys($r->json()));
        $this->assertStringNotContainsString('secret', $r->getContent());
        $this->assertStringNotContainsString('RuntimeException', $r->getContent());
        $this->assertStringNotContainsString('/var/www', $r->getContent());
    }

    public function test_other_http_errors_also_hide_details_in_debug_mode(): void
    {
        config(['app.debug' => true]);
        $r = $this->postJson('/api/v1/auth/me')->assertStatus(405);
        $this->assertSame(['message'], array_keys($r->json()));
    }
}
