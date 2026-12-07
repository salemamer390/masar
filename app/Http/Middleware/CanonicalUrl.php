<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * One public address per page, so search engines index a single URL:
 * - www.odirhr.com -> odirhr.com (301)
 * - /index.php and /public/index.php -> / (301)
 * - trailing-slash URLs -> the same URL without the slash (301, GET/HEAD only)
 * - the freedev.app test copy is served with a noindex header, so Google keeps it out of results
 */
class CanonicalUrl
{
    public const HOST = 'odirhr.com';

    public function handle(Request $request, Closure $next): Response
    {
        $host = strtolower($request->getHost());
        $uri = (string) $request->server->get('REQUEST_URI', '/');
        $path = (string) (parse_url($uri, PHP_URL_PATH) ?: '/');
        $query = (string) $request->server->get('QUERY_STRING', '');
        $suffix = $query !== '' ? '?'.$query : '';
        $safeMethod = in_array($request->getMethod(), ['GET', 'HEAD'], true);

        if ($safeMethod) {
            if ($host === 'www.'.self::HOST) {
                return redirect()->to('https://'.self::HOST.$path.$suffix, 301);
            }

            if ($host === self::HOST) {
                if (in_array($path, ['/index.php', '/public', '/public/', '/public/index.php'], true)) {
                    return redirect()->to('https://'.self::HOST.'/'.$suffix, 301);
                }
                if ($path !== '/' && substr($path, -1) === '/') {
                    return redirect()->to('https://'.self::HOST.rtrim($path, '/').$suffix, 301);
                }
            }
        }

        $response = $next($request);

        if ($host !== self::HOST && str_ends_with($host, 'freedev.app')) {
            $response->headers->set('X-Robots-Tag', 'noindex, nofollow');
        }

        return $response;
    }

    /** Clean public URL of the current page, always on the primary host. */
    public static function canonical(Request $request): string
    {
        $path = '/'.trim($request->path(), '/');
        if ($path === '/index.php' || $path === '/public/index.php') {
            $path = '/';
        }

        return 'https://'.self::HOST.($path === '/' ? '' : $path);
    }
}
