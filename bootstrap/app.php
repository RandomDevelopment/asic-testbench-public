<?php

use App\Http\Middleware\ApplianceSession;
use Illuminate\Contracts\Auth\Middleware\AuthenticatesRequests;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Illuminate\Session\Middleware\AuthenticateSession;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(web: __DIR__.'/../routes/web.php', commands: __DIR__.'/../routes/console.php')
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->trustProxies(headers: Request::HEADER_X_FORWARDED_FOR | Request::HEADER_X_FORWARDED_PROTO);
        $middleware->web(append: [ApplianceSession::class, AuthenticateSession::class]);
        $middleware->prependToPriorityList(AuthenticatesRequests::class, ApplianceSession::class);
        $middleware->redirectUsersTo('/bench');
        $middleware->trimStrings(except: ['vnish_password', 'pool_secret_value']);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->dontFlash(['setup_code', 'uri', 'vnish_password', 'pool_secret_value']);
    })
    ->create();
