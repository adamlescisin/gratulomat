<?php

use App\Http\Middleware\RobotsHeaders;
use App\Http\Middleware\SetGuestLocale;
use App\Http\Middleware\SiteMode;
use App\Models\Setting;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Illuminate\Support\ViewErrorBag;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware) {
        $middleware->encryptCookies(except: []);
        // Skutečná IP návštěvníka za Cloudflare (https://www.cloudflare.com/ips/) a vnitřní sítí hostingu.
        // Bez toho by všichni za stejným uzlem Cloudflare sdíleli jednu IP a společný limit požadavků (429).
        // X-Forwarded-For od jiných adres se ignoruje (nejde podvrhnout přímým přístupem na server).
        $middleware->trustProxies(at: [
            '173.245.48.0/20', '103.21.244.0/22', '103.22.200.0/22', '103.31.4.0/22', '141.101.64.0/18', '108.162.192.0/18',
            '190.93.240.0/20', '188.114.96.0/20', '197.234.240.0/22', '198.41.128.0/17', '162.158.0.0/15', '104.16.0.0/13',
            '104.24.0.0/14', '172.64.0.0/13', '131.0.72.0/22',
            '2400:cb00::/32', '2606:4700::/32', '2803:f800::/32', '2405:b500::/32', '2405:8100::/32', '2a06:98c0::/29', '2c0f:f248::/32',
            '127.0.0.1', '::1', '10.0.0.0/8', '172.16.0.0/12', '192.168.0.0/16',
        ],
            headers: Request::HEADER_X_FORWARDED_FOR | Request::HEADER_X_FORWARDED_PROTO | Request::HEADER_X_FORWARDED_PORT | Request::HEADER_X_FORWARDED_HOST);
        // Globálně (i pro 404 a odpovědi bez webového middlewaru): noindex všude mimo veřejný marketing.
        $middleware->append(RobotsHeaders::class);
        $middleware->web(append: [
            SetGuestLocale::class,
            SiteMode::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions) {
        // Neexistující stránka v režimu Připravujeme / Údržba = coming soon / údržba (i neznámé adresy událostí);
        // chybějící soubory (ukázkové video, hudba, logo) zůstávají skutečnou 404.
        $exceptions->render(function (NotFoundHttpException $e, Request $request) {
            if ($request->expectsJson() || $request->is('api/*', 'backoffice', 'backoffice/*', '*/admin', '*/admin/*', '*/api/*', '*/m/*', 'ukazka/*', 'hudba/*', 'znacka/*')) {
                return null;
            }
            $mode = Setting::siteMode();
            if ($mode === 'maintenance') {
                return response()->view('site.maintenance', status: 503)->header('Retry-After', '600');
            }
            if ($mode === 'coming_soon') {
                // U adres mimo routy neběží webový middleware – chybové hlášky formuláře doplníme prázdné.
                return response()->view('site.coming-soon', ['errors' => new ViewErrorBag])
                    ->header('X-Robots-Tag', RobotsHeaders::NOINDEX);
            }

            return null;
        });
    })->create();
