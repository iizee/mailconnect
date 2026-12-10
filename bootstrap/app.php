<?php

use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use League\OAuth2\Server\Exception\OAuthServerException;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $isPreviewTool = fn (Request $request): bool => $request->is('ui-preview/tools/*');
        $middleware->trimStrings(except: [$isPreviewTool]);
        $middleware->convertEmptyStringsToNull(except: [$isPreviewTool]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->dontReport([OAuthServerException::class]);
        $exceptions->dontFlash(['code', 'code_verifier', 'refresh_token', 'client_secret', 'auth_token']);

        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );
    })->create();
