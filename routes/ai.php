<?php

use App\Http\Middleware\AuthenticateMcpAdmin;
use App\Http\Middleware\ValidateMcpOAuth;
use App\Mcp\OAuth\ConnectorOAuth;
use App\Mcp\Servers\ZaksysMailConnect;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Route;
use Laravel\Mcp\Facades\Mcp;
use Laravel\Mcp\Server\Middleware\AddWwwAuthenticateHeader;
use Laravel\Passport\Http\Controllers\AccessTokenController;
use Laravel\Passport\Http\Controllers\ApproveAuthorizationController;
use Laravel\Passport\Http\Controllers\AuthorizationController;
use Laravel\Passport\Http\Controllers\DenyAuthorizationController;

Mcp::web('/mcp', ZaksysMailConnect::class)
    ->withoutMiddleware(AddWwwAuthenticateHeader::class)
    ->middleware(AuthenticateMcpAdmin::class);

$protectedResource = fn (): JsonResponse => response()->json([
    'resource' => ConnectorOAuth::resource(),
    'authorization_servers' => [ConnectorOAuth::issuer()],
    'scopes_supported' => [ConnectorOAuth::SCOPE],
    'bearer_methods_supported' => ['header'],
]);

Route::get('/.well-known/oauth-protected-resource', $protectedResource);
Route::get('/.well-known/oauth-protected-resource/mcp', $protectedResource);

Route::get('/.well-known/oauth-authorization-server', fn (): JsonResponse => response()->json([
    'issuer' => ConnectorOAuth::issuer(),
    'authorization_endpoint' => ConnectorOAuth::issuer().route('passport.authorizations.authorize', absolute: false),
    'token_endpoint' => ConnectorOAuth::issuer().route('passport.token', absolute: false),
    'response_types_supported' => ['code'],
    'code_challenge_methods_supported' => ['S256'],
    'scopes_supported' => [ConnectorOAuth::SCOPE],
    'grant_types_supported' => ['authorization_code', 'refresh_token'],
    'token_endpoint_auth_methods_supported' => ['none', 'client_secret_basic', 'client_secret_post'],
]));

Route::prefix('oauth')->name('passport.')->group(function (): void {
    Route::post('/token', [AccessTokenController::class, 'issueToken'])
        ->middleware(['throttle:60,1', ValidateMcpOAuth::class])->name('token');

    Route::middleware(['web', ValidateMcpOAuth::class])->name('authorizations.')->group(function (): void {
        Route::get('/authorize', [AuthorizationController::class, 'authorize'])
            ->middleware('throttle:60,1')->name('authorize');

        Route::middleware(['auth:web', 'can:active-admin'])->group(function (): void {
            Route::post('/authorize', [ApproveAuthorizationController::class, 'approve'])->name('approve');
            Route::delete('/authorize', [DenyAuthorizationController::class, 'deny'])->name('deny');
        });
    });
});
