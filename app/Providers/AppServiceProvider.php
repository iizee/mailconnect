<?php

namespace App\Providers;

use App\Mcp\OAuth\ConnectorOAuth;
use App\Mcp\OAuth\ResourceAccessToken;
use App\Mcp\OAuth\ResourceAccessTokenRepository;
use App\Models\User;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Contracts\Encryption\Encrypter;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Str;
use Laravel\Passport\Bridge\AccessTokenRepository;
use Laravel\Passport\Events\AccessTokenCreated;
use Laravel\Passport\Passport;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        Passport::ignoreRoutes();

        $this->app->bind(AccessTokenRepository::class, ResourceAccessTokenRepository::class);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        if ($this->app->isProduction()) {
            URL::forceHttps();
        }

        Gate::define('active-admin', fn (User $user): bool => $user->is_active);

        Passport::tokensCan([ConnectorOAuth::SCOPE => 'Access Zaksys Mail Connect']);
        Passport::defaultScopes([ConnectorOAuth::SCOPE]);
        Passport::tokensExpireIn(new \DateInterval('PT15M'));
        Passport::refreshTokensExpireIn(new \DateInterval('P30D'));
        Passport::encryptTokensUsing(fn (Encrypter $encrypter): string => hash_hkdf(
            'sha256',
            $encrypter->getKey(),
            info: 'zaksys-oauth:'.ConnectorOAuth::resource(),
        ));
        Passport::useAccessTokenEntity(ResourceAccessToken::class);
        Passport::authorizationView('auth.authorize');

        Event::listen(function (AccessTokenCreated $event): void {
            $adminId = $event->userId;
            Passport::token()->getConnection()->afterCommit(fn () => Log::info(
                'MCP access issued.',
                ['administrator_id' => $adminId],
            ));
        });

        RateLimiter::for('admin-login', function (Request $request): array {
            $email = $request->input('email');
            $email = is_string($email) ? Str::lower(trim($email)) : '';

            return [
                Limit::perMinute(30)->by('ip:'.$request->ip()),
                Limit::perMinute(5)->by('account:'.hash('sha256', $email).'|'.$request->ip()),
            ];
        });
    }
}
