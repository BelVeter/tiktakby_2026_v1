<?php

namespace App\Http\Controllers;

use Illuminate\Http\JsonResponse;

/**
 * Свежий CSRF-токен для страниц, открытых дольше жизни сессии (SESSION_LIFETIME = 120 мин).
 * Без него форма брони костюма получала 419 и молчала — клиенты жали «Забронировать» по 7–15 раз
 * (логи 27.11 и 01.12.2026). public/js/l3.js (kbPost) берёт токен здесь и один раз повторяет запрос.
 * Ответ привязан к сессии — кэшировать нельзя.
 */
class CsrfTokenController extends Controller
{
    public function show(): JsonResponse
    {
        return response()
            ->json(['token' => csrf_token()])
            ->header('Cache-Control', 'no-store, private');
    }
}
