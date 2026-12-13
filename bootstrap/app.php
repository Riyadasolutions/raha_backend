<?php

use App\Exceptions\DomainRuleException;
use App\Http\Middleware\EnforceSessionPolicy;
use App\Http\Middleware\EnsureAccountType;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        apiPrefix: 'api/v1',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->alias([
            'account' => EnsureAccountType::class,
            'session.policy' => EnforceSessionPolicy::class,
        ]);
        // Free text may not carry HTML/script markup (letters, prints, PDF reports and exports show it later).
        $middleware->appendToGroup('api', \App\Http\Middleware\RejectMarkup::class);
        // Answers in English when the request says X-Lang: en.
        $middleware->appendToGroup('api', \App\Http\Middleware\TranslateApiMessages::class);
        // Authenticated API group: Sanctum bearer token + server-side session policy.
        $middleware->group('raha.auth', ['auth:sanctum', 'session.policy']);
        // The API has no sign-in page to send a guest to: with no token the answer is always 401 (never a redirect to a missing route).
        $middleware->redirectGuestsTo(fn () => null);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(fn (Request $request) => $request->is('api/*') || $request->expectsJson());

        $exceptions->render(fn (DomainRuleException $e) => response()->json(array_merge(['message' => $e->getMessage()], $e->extra), $e->status));
        $exceptions->render(fn (AuthenticationException $e, Request $request) => $request->is('api/*')
            ? response()->json(['message' => 'انتهت الجلسة. سجّل الدخول مرة أخرى.', 'code' => 'UNAUTHENTICATED'], 401) : null);
        $exceptions->render(fn (AuthorizationException|AccessDeniedHttpException $e, Request $request) => $request->is('api/*')
            ? response()->json(['message' => 'لا تملك صلاحية تنفيذ هذا الإجراء.'], 403) : null);
        $exceptions->render(fn (ModelNotFoundException|NotFoundHttpException $e, Request $request) => $request->is('api/*')
            ? response()->json(['message' => 'السجل غير موجود.'], 404) : null);
        // Rate limit: a message that says how long to wait (and the seconds, so the UI can say it in its own language) instead of "Too Many Attempts.".
        $exceptions->render(function (\Symfony\Component\HttpKernel\Exception\TooManyRequestsHttpException $e, Request $request) {
            if (! $request->is('api/*')) {
                return null;
            }
            $wait = max(1, (int) ($e->getHeaders()['Retry-After'] ?? 60));
            $minutes = (int) ceil($wait / 60);

            return response()->json([
                'message' => $minutes <= 1 ? 'محاولات كثيرة. حاول مرة أخرى بعد دقيقة.' : "محاولات كثيرة. حاول مرة أخرى بعد {$minutes} دقائق.",
                'code' => 'TOO_MANY_REQUESTS', 'retryAfter' => $wait,
            ], 429, $e->getHeaders());
        });
        $exceptions->render(fn (ValidationException $e, Request $request) => $request->is('api/*')
            ? response()->json(['message' => collect($e->errors())->flatten()->first() ?? 'البيانات المدخلة غير صحيحة.', 'errors' => $e->errors()], 422) : null);
        // Anything else on the API answers a short message only, even when APP_DEBUG is on by mistake: no exception class, file, line or
        // stack trace ever leaves the server (the details stay in the log, which `report()` still writes).
        $exceptions->render(function (\Throwable $e, Request $request) {
            if (! $request->is('api/*')) {
                return null;
            }
            $status = $e instanceof HttpExceptionInterface ? $e->getStatusCode() : 500;
            $headers = $e instanceof HttpExceptionInterface ? $e->getHeaders() : [];

            return response()->json(['message' => $status >= 500 ? 'حدث خطأ في الخادم. حاول مرة أخرى لاحقًا.' : ($status === 405 ? 'طريقة الطلب غير مدعومة.' : 'تعذر تنفيذ الطلب.')], $status, $headers);
        });
    })->create();
