<?php

use App\Http\Middleware\EnsureUserHasPermission;
use App\Http\Middleware\EnsureUserHasRole;
use App\Http\Middleware\EnsureUserIsActive;
use App\Http\Middleware\HandleAppearance;
use App\Http\Middleware\HandleInertiaRequests;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Middleware\AddLinkHeadersForPreloadedAssets;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Symfony\Component\HttpFoundation\Response as SymfonyResponse;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->encryptCookies(except: ['appearance', 'sidebar_state']);

        $middleware->web(append: [
            HandleAppearance::class,
            EnsureUserIsActive::class,
            HandleInertiaRequests::class,
            AddLinkHeadersForPreloadedAssets::class,
        ]);

        $middleware->alias([
            'role' => EnsureUserHasRole::class,
            'permission' => EnsureUserHasPermission::class,
        ]);

        /*
         * The payment webhook is posted by PayChangu rather than by a browser, so
         * it carries no session and no CSRF token. It verifies its own callers
         * with a signature over the raw body instead - see the controller.
         */
        $middleware->validateCsrfTokens(except: ['webhooks/paychangu']);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );

        /*
         * Two failures land on guests most often, and both used to arrive as
         * Laravel's stock page: a 404 whose body was a single byte, and a 419
         * saying "Page Expired" after a booking form sat open past the session's
         * two hours. Old links, renamed rooms and mistyped addresses explain
         * themselves; a timed-out form has to say that nothing was charged.
         *
         * A 419 only ever arrives on a write, so the method guard that protects
         * the 404 from rendering pages for POSTs is the other way round here.
         */
        $exceptions->respond(function (SymfonyResponse $response, Throwable $error, Request $request) {
            $status = $response->getStatusCode();

            $renderable = in_array($status, [404, 419, 500], true)
                && ! $request->expectsJson()
                && ! $request->is('admin/*', 'build/*', 'bucket/*', 'storage/*')
                && ($status === 419 || $request->isMethod('GET'))
                // A crash in production is a guest's problem, so it gets the
                // site. The same crash locally is ours, so it keeps the trace.
                && ($status !== 500 || ! config('app.debug'));

            if (! $renderable) {
                return $response;
            }

            try {
                return Inertia::render('public/error', ['status' => $status])
                    ->toResponse($request)
                    ->setStatusCode($status);
            } catch (Throwable $renderError) {
                report($renderError);

                // If the page cannot be built, the original response is still
                // better than a second exception on the way out.
                return $response;
            }
        });
    })->create();
