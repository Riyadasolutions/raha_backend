<?php

namespace App\Http\Middleware;

use App\Support\Translator;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * "Reply in English when the request asks for English": the app sends X-Lang: en while its interface is English, and the
 * answer's message (and each validation error) is written in English. Anything the server has no English for stays Arabic.
 * Data fields are never touched.
 */
class TranslateApiMessages
{
    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);
        if (strtolower(trim((string) $request->header('X-Lang'))) !== 'en' || ! $response instanceof JsonResponse) {
            return $response;
        }
        $data = $response->getData(true);
        if (! is_array($data)) {
            return $response;
        }
        if (isset($data['message']) && is_string($data['message'])) {
            $data['message'] = Translator::en($data['message']) ?? $data['message'];
        }
        if (isset($data['errors']) && is_array($data['errors'])) {
            $data['errors'] = array_map(fn ($list) => is_array($list) ? array_map(fn ($m) => is_string($m) ? (Translator::en($m) ?? $m) : $m, $list) : $list, $data['errors']);
        }

        return $response->setData($data);
    }
}
