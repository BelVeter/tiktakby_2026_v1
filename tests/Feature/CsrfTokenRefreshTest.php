<?php

namespace Tests\Feature;

use Tests\TestCase;

/**
 * GET /csrf-token — свежий CSRF-токен для форм, открытых дольше жизни сессии (SESSION_LIFETIME = 120 мин).
 * Форма брони костюма (public/js/l3.js, kbPost) на ответ 419 берёт здесь токен и один раз повторяет запрос.
 */
class CsrfTokenRefreshTest extends TestCase
{
    public function test_returns_token_of_current_session(): void
    {
        $response = $this->get('/csrf-token');

        $response->assertOk();
        $token = $response->json('token');
        $this->assertIsString($token);
        $this->assertSame(40, strlen($token));
        $this->assertSame(session()->token(), $token);
    }

    public function test_is_never_cached(): void
    {
        $cacheControl = (string) $this->get('/csrf-token')->headers->get('Cache-Control');

        $this->assertStringContainsString('no-store', $cacheControl);
        $this->assertStringContainsString('private', $cacheControl);
    }
}
