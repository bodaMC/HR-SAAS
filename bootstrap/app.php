<?php

use App\Http\Middleware\EnsureTenantContext;
use App\Http\Middleware\SetApiLocale;
use Illuminate\Auth\Middleware\Authenticate;
use Illuminate\Auth\Middleware\Authorize;
use Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse;
use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Http\Request;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Routing\Middleware\ThrottleRequestsWithRedis;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\Validation\ValidationException;
use Illuminate\View\Middleware\ShareErrorsFromSession;
use Laravel\Sanctum\Http\Middleware\EnsureFrontendRequestsAreStateful;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->alias([
            'tenant' => EnsureTenantContext::class,
        ]);

        $middleware->api(append: [SetApiLocale::class]);

        $middleware->priority([
            EncryptCookies::class,
            AddQueuedCookiesToResponse::class,
            StartSession::class,
            ShareErrorsFromSession::class,
            ValidateCsrfToken::class,
            EnsureFrontendRequestsAreStateful::class,
            ThrottleRequests::class,
            ThrottleRequestsWithRedis::class,
            Authenticate::class,
            EnsureTenantContext::class,
            SubstituteBindings::class,
            Authorize::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->dontReportWhen(fn (Throwable $e) => $e instanceof QueryException
            && request()->is('api/v1/attendance/*'));
        $exceptions->render(function (QueryException $e, Request $request) {
            if ($request->is('api/v1/attendance/*')) {
                return response()->json(['code' => 'unavailable'], 503);
            }

            return null;
        });

        // A national-ID unique violation is an expected, handled outcome. Do not
        // report it: the exception's SQL bindings contain the full ID and must
        // never reach the general log.
        $exceptions->dontReportWhen(
            fn (Throwable $e) => $e instanceof UniqueConstraintViolationException
                && (str_contains($e->getMessage(), 'employees_company_national_id_unique') || str_contains($e->getMessage(), 'employees.national_id'))
        );

        // Concurrent duplicate national ID: the DB unique index won the race.
        // Map it to the same field-level 422 as validation, without leaking SQL.
        $exceptions->render(function (UniqueConstraintViolationException $e, Request $request) {
            if (($request->is('api/*') || $request->expectsJson()) && (str_contains($e->getMessage(), 'employees_company_national_id_unique') || str_contains($e->getMessage(), 'employees.national_id'))) {
                $msg = __('national_id.duplicate');

                return response()->json(['message' => $msg, 'errors' => ['national_id' => [$msg]]], 422);
            }

            return null;
        });

        // Project API validation: add the stable lang keys behind the localized messages so the web layer can show exact, translated text without passing backend text through.
        $exceptions->render(function (ValidationException $e, Request $request) {
            if (! $request->is('api/v1/projects', 'api/v1/projects/*', 'api/v1/project-roles', 'api/v1/project-roles/*', 'api/v1/project-phase-templates', 'api/v1/project-phase-templates/*', 'api/v1/work-policies', 'api/v1/work-policies/*', 'api/v1/approval-routes', 'api/v1/approval-routes/*', 'api/v1/routing-preview', 'api/v1/approvals', 'api/v1/leave-requests', 'api/v1/leave-requests/*', 'api/v1/permission-requests', 'api/v1/permission-requests/*')) {
                return null;
            }
            $group = match (true) {
                $request->is('api/v1/work-policies', 'api/v1/work-policies/*') => 'work_policies',
                $request->is('api/v1/approval-routes', 'api/v1/approval-routes/*', 'api/v1/routing-preview', 'api/v1/approvals', 'api/v1/leave-requests', 'api/v1/leave-requests/*', 'api/v1/permission-requests', 'api/v1/permission-requests/*') => 'approvals',
                default => 'projects',
            };
            $known = [];
            foreach (['en', 'ar'] as $l) {
                foreach ((array) trans($group, [], $l) as $k => $v) {
                    if (is_string($v)) {
                        $known[$v] = $k;
                    }
                }
            }
            $codes = [];
            foreach ($e->errors() as $field => $messages) {
                foreach ($messages as $m) {
                    if (isset($known[$m])) {
                        $codes[$field][] = $known[$m];
                    }
                }
            }

            return response()->json(['message' => $e->getMessage(), 'errors' => $e->errors(), 'codes' => $codes], 422);
        });

        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );
    })->create();
