<?php

use App\Http\Middleware\CheckExpertApproval;
use App\Http\Middleware\EndIdleSession;
use App\Http\Middleware\EnsureExpertIsAdmin;
use App\Http\Middleware\EnsureExpertIsAuthenticated;
use App\Http\Middleware\EnsureExpertIsCapsa;
use App\Http\Middleware\EnsureExpertIsStaff;
use App\Http\Middleware\EnsureProfileIsComplete;
use App\Http\Middleware\PreventBackHistory;
use App\Http\Middleware\PreventRequestForgery;
use App\Http\Middleware\SecurityHeaders;
use App\Http\Middleware\ServerTiming;
use App\Http\Middleware\TrackExpertActivity;
use App\Http\Middleware\TrackStudentActivity;
use Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse;
use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery as LaravelPreventRequestForgery;
use Illuminate\Http\Request;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\Support\Facades\Route;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        // Plain health check: Laravel's built-in /up page loads a script from a CDN
        then: fn () => Route::get('/up', fn () => response('OK')),
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->alias([
            'profile.complete' => EnsureProfileIsComplete::class,
            'expert.auth' => EnsureExpertIsAuthenticated::class,
            'expert.admin' => EnsureExpertIsAdmin::class,
            'expert.capsa' => EnsureExpertIsCapsa::class,
            'expert.staff' => EnsureExpertIsStaff::class,
            'expert.approved' => CheckExpertApproval::class,
            'no.cache' => PreventBackHistory::class,
            'track.expert' => TrackExpertActivity::class,
            'track.student' => TrackStudentActivity::class,
        ]);

        $middleware->api(prepend: [
            EncryptCookies::class,
            AddQueuedCookiesToResponse::class,
            StartSession::class,
        ]);

        // The server's HTTPS is done by a proxy in front of this container
        // (README), which talks to it over plain HTTP. Trusting the proxy's
        // X-Forwarded-* headers is what tells the app the visitor is on
        // https://: without it every address it wrote - the Google sign-in's
        // among them - began http://, and the browser refused to call it from
        // an https:// page ("CapsTrack could not be reached").
        // TRUSTED_PROXIES narrows it to the proxy's own addresses, comma-separated.
        $proxies = (string) env('TRUSTED_PROXIES', '*');
        $middleware->trustProxies(at: $proxies === '*' ? '*' : array_map('trim', explode(',', $proxies)));

        // On every response: web pages, the API, files and the health check.
        $middleware->append(SecurityHeaders::class);

        // A saved report's column separators are " · ", ", ", a new line: trimming would ruin them.
        // The controller trims the table name itself. By path: this runs before the route is known.
        $middleware->trimStrings(except: [fn (Request $request) => $request->is('capsa/reports/tables*')]);

        // Local only: where each request's time went, in the browser's Network > Timing.
        $middleware->prepend(ServerTiming::class);

        // Thirty idle minutes and anyone signed in, on any portal, is signed out.
        $middleware->web(append: [EndIdleSession::class], replace: [LaravelPreventRequestForgery::class => PreventRequestForgery::class]);
        $middleware->api(append: [EndIdleSession::class]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        // Anything under api/* answers in JSON whatever the caller asked for.
        // Everywhere else, honour what the caller actually asked for: a
        // fetch() sending Accept: application/json was being handed an HTML
        // error page, and calling .json() on that is where the student-facing
        // "Unexpected token '<'" came from. Ordinary form posts send no such
        // header, so they still redirect back with the errors in the session.
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );
    })->create();
