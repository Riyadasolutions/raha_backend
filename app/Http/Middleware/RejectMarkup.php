<?php

namespace App\Http\Middleware;

use App\Exceptions\DomainRuleException;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Free text is stored and later shown by letters, prints, PDF reports and exports. HTML/script markup has no place in it, so a
 * write request carrying a tag (<script>, <img onerror=…>, …) or a javascript: URL is refused before anything is saved.
 * Passwords, codes and tokens are left alone (they may legitimately contain any character).
 */
class RejectMarkup
{
    public const MESSAGE = 'لا يُسمح بإدخال وسوم أو أكواد برمجية داخل النص.';

    private const SKIP_KEYS = '/pass|^current$|^next$|token|secret|^code$|otp/i';

    public function handle(Request $request, Closure $next): Response
    {
        if (in_array($request->method(), ['POST', 'PUT', 'PATCH'], true) && $this->hasMarkup($request->json()->all() + $request->request->all())) {
            throw new DomainRuleException(self::MESSAGE, 422);
        }

        return $next($request);
    }

    public static function looksLikeMarkup(string $v): bool
    {
        return (bool) preg_match('/<\s*\/?\s*[a-z!?]|javascript\s*:/i', $v);
    }

    private function hasMarkup(array $data): bool
    {
        foreach ($data as $key => $v) {
            if (is_string($key) && preg_match(self::SKIP_KEYS, $key)) {
                continue;
            }
            if (is_array($v) ? $this->hasMarkup($v) : (is_string($v) && self::looksLikeMarkup($v))) {
                return true;
            }
        }

        return false;
    }
}
