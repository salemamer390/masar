<?php

use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware) {
        $middleware->validateCsrfTokens(except: [
            'iclock/*',
            'api/fingerprint-bridge/*',
        ]);
        // One public URL per page (www, /index.php, trailing slash) and noindex on the test host.
        $middleware->prepend(\App\Http\Middleware\CanonicalUrl::class);
        // A password change (including an Owner reset) ends that user's other open sessions on any session driver.
        $middleware->appendToGroup('web', \App\Http\Middleware\EndSessionsAfterPasswordChange::class);
        $middleware->appendToGroup('web', \App\Http\Middleware\SecurityHeaders::class);
        $middleware->appendToGroup('web', \App\Http\Middleware\SetLocale::class);
        $middleware->appendToGroup('web', \App\Http\Middleware\RunOvertimeGapReminders::class);
        // The employee self-service account is confined to /me on every request.
        $middleware->appendToGroup('web', \App\Http\Middleware\EmployeePortalOnly::class);
        $middleware->alias([
            'permission' => \App\Http\Middleware\CheckPermission::class,
            'superadmin' => \App\Http\Middleware\SuperAdminOnly::class,
            'global_superadmin' => \App\Http\Middleware\GlobalSuperAdminOnly::class,
            'owner' => \App\Http\Middleware\OwnerOnly::class,
            'companymanager' => \App\Http\Middleware\CompanyManagerOnly::class,
            'subscription' => \App\Http\Middleware\EnsureActiveCompanySubscription::class,
            'no_auth_cache' => \App\Http\Middleware\PreventAuthenticatedPageCache::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions) {
        // The employee's punch is a plain form post from a page that can sit open all day,
        // so an expired token lands back on his page with one sentence instead of a bare error.
        $exceptions->render(function (\Illuminate\Session\TokenMismatchException $e, $request) {
            if ($request->is('me/punch') && $request->user()) {
                return redirect()->route('me.index')->with('punch_error', __('انتهت صلاحية الصفحة، حدّث الصفحة وجرّب تاني.'));
            }
        });
    })
    ->booted(function () {
        \Illuminate\Support\Facades\Event::listen(\Illuminate\Auth\Events\Login::class, function ($event) {
            if ($event->guard === 'web') \App\Http\Middleware\EndSessionsAfterPasswordChange::fingerprint($event->user);
        });
        // The interface and validation messages are Arabic; month and weekday names produced
        // by translatedFormat() keep their existing English output.
        \Illuminate\Support\Facades\Date::setLocale('en');
    })
    ->create();
