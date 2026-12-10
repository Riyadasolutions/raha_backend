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
        // Entity-encoded tags (&lt; &#60; &#x3c;) are the same payload once something decodes them.
        $decoded = html_entity_decode($v, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        foreach ([$v, $decoded] as $s) {
            if (preg_match('/<\s*\/?\s*[a-z!?]|javascript\s*:|vbscript\s*:|\bdata\s*:\s*text\/html/i', $s)) {
                return true;
            }
            // An event handler, or an attribute written after a quote that closes the one it was typed into (" onmouseover="…").
            if (preg_match('/(?<![a-z0-9])on[a-z]{3,}\s*=|["\']\s*[\w:-]+\s*=\s*["\']?/i', $s)) {
                return true;
            }
            // A spreadsheet formula: =…, @SUM(…), +cmd|…, -cmd(…).
            if (preg_match('/^\s*[=＝]|^\s*[@+\-]\s*[a-z]+\s*[(|!]/iu', $s)) {
                return true;
            }
        }
        return (bool) preg_match('/&(?:amp;)*(?:lt|gt|#0*60|#0*62|#x0*3[ce]);/i', $v);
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
