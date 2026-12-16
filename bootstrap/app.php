<?php

use Illuminate\Console\Scheduling\Schedule;

use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        channels: __DIR__.'/../routes/channels.php',
        health: '/up',
    )
    ->withSchedule(function (Schedule $schedule): void {
        $schedule->command('auctions:expire-winner-confirmations')->everyMinute()->withoutOverlapping();
        $schedule->command('auctions:reconcile-schedules')->everyMinute()->withoutOverlapping();
    })
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->alias([
            'permission' => \App\Http\Middleware\EnsurePermission::class,
            'kyc.verified' => \App\Http\Middleware\EnsureKycVerified::class,
            'token.context' => \App\Http\Middleware\EnsureTokenContext::class,
        ]);

        $middleware->trustProxies(at: '*');

        // Every API route gets an optional user resolve so public endpoints can
        // vary their response for signed-in callers without requiring a token.
        $middleware->appendToGroup('api', \App\Http\Middleware\ResolveOptionalUser::class);
        $middleware->appendToGroup('api', \App\Http\Middleware\SecurityHeaders::class);

        // This is a token API with no web login page. Never redirect guests
        // to a "login" route (it does not exist and turned every
        // unauthenticated request into a 500); they get a 401 JSON instead.
        $middleware->redirectGuestsTo(fn () => null);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        // API and broadcasting-auth callers always receive JSON errors, even
        // when a client omits the "Accept: application/json" header.
        $exceptions->shouldRenderJsonWhen(
            fn ($request) => $request->is('api/*', 'broadcasting/*') || $request->expectsJson()
        );
    })->create();
