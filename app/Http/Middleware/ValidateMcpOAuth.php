<?php

namespace App\Http\Middleware;

use App\Mcp\OAuth\ConnectorOAuth;
use Closure;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Laravel\Passport\ClientRepository;
use Symfony\Component\HttpFoundation\Response;

class ValidateMcpOAuth
{
    public function __construct(private ClientRepository $clients) {}

    public function handle(Request $request, Closure $next): Response
    {
        $route = $request->route()->getName();

        if ($route === 'passport.authorizations.authorize' || $route === 'passport.token') {
            $isTokenRequest = $route === 'passport.token';
            $clientId = $isTokenRequest ? $request->post('client_id', $request->getUser()) : $request->query('client_id');
            $client = is_string($clientId) && ConnectorOAuth::acceptsClient($clientId)
                ? $this->clients->findActive($clientId)
                : null;

            if (! $client) {
                return $this->error('invalid_client');
            }

            $resource = $isTokenRequest ? $request->post('resource') : $request->query('resource');
            $grantType = $request->post('grant_type');

            if ($resource !== ConnectorOAuth::resource() &&
                ! ($isTokenRequest && $grantType === 'refresh_token' && $resource === null)) {
                return $this->error('invalid_target');
            }

            if ($route === 'passport.authorizations.authorize') {
                $challenge = $request->query('code_challenge');
                $redirect = $request->query('redirect_uri');

                if ($request->query('response_type') !== 'code' ||
                    $request->query('code_challenge_method') !== 'S256' ||
                    ! is_string($challenge) || ! preg_match('/\A[A-Za-z0-9_-]{43}\z/', $challenge) ||
                    ! in_array($redirect, $client->redirect_uris, true) ||
                    (app()->isProduction() && ! preg_match('~\Ahttps://chatgpt\.com/(?:connector/oauth/[A-Za-z0-9_-]+|connector_platform_oauth_redirect)\z~', $redirect))) {
                    return $this->error('invalid_request');
                }

                if ($request->query('scope', ConnectorOAuth::SCOPE) !== ConnectorOAuth::SCOPE) {
                    return $this->error('invalid_scope');
                }

                if ($request->user('web')) {
                    Gate::forUser($request->user('web'))->authorize('active-admin');
                }

                $request->query->set('prompt', 'consent');
            } elseif (! in_array($grantType, ['authorization_code', 'refresh_token'], true)) {
                return $this->error('unsupported_grant_type');
            } elseif ($grantType === 'authorization_code') {
                $verifier = $request->post('code_verifier');
                if (! is_string($verifier) || ! preg_match('/\A[A-Za-z0-9._~-]{43,128}\z/', $verifier)) {
                    return $this->error('invalid_request');
                }
            }
        }

        $response = $route === 'passport.token'
            ? $client->getConnection()->transaction(function () use ($client, $next, $request): Response {
                $client->newQuery()->whereKey($client->getKey())->lockForUpdate()->firstOrFail();

                $response = $next($request);
                if ($response->getStatusCode() >= 400) {
                    throw new HttpResponseException($response);
                }

                return $response;
            })
            : $next($request);
        $response->headers->set('Cache-Control', 'no-store');
        $response->headers->set('Referrer-Policy', 'no-referrer');
        $response->headers->set('X-Frame-Options', 'DENY');

        return $response;
    }

    private function error(string $error): Response
    {
        return response()->json(['error' => $error], 400, [
            'Cache-Control' => 'no-store',
            'Referrer-Policy' => 'no-referrer',
        ]);
    }
}
