<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * The employee self-service account can open exactly one page: its own /me.
 *
 * Every other route of the application - the HR screens, the owner panel, the
 * API, the fingerprint endpoints - is refused for that account. The check lives
 * in one place so a route added later is closed by default instead of open by
 * accident.
 */
class EmployeePortalOnly
{
    /** Route names the employee account may reach. */
    private const ALLOWED_ROUTES = [
        'me.index',
        'me.password',
        'logout',
        'locale.switch',
        'account.locked',
    ];

    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if (!$user || $user->role?->name !== 'employee') {
            return $next($request);
        }

        // The company switch is checked on every request, so an open employee
        // session ends the moment the company turns the portal off.
        if (!$user->company?->employee_portal_enabled) {
            auth()->logout();
            $request->session()->invalidate();
            $request->session()->regenerateToken();

            return $request->expectsJson()
                ? response()->json(['success' => false, 'message' => __('صفحة الموظف متوقفة حاليًا.')], 403)
                : redirect()->route('login')->withErrors(['email' => __('صفحة الموظف متوقفة حاليًا في شركتك.')]);
        }

        $route = $request->route()?->getName();

        if ($route !== null && in_array($route, self::ALLOWED_ROUTES, true)) {
            return $next($request);
        }

        // The payslip download is the one record-scoped URL the page links to;
        // the controller checks the record belongs to this employee.
        if ($request->routeIs('me.payslip')) {
            return $next($request);
        }

        if ($request->expectsJson() || $request->is('api/*') || $request->is('mobile/*')) {
            return response()->json(['success' => false, 'message' => __('غير مصرح.')], 403);
        }

        return redirect()->route('me.index');
    }
}
