<?php

namespace App\Http\Middleware;

use App\Mcp\OAuth\ConnectorOAuth;
use App\Models\User;
use Closure;
use DateTimeImmutable;
use DateTimeInterface;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Laravel\Passport\AccessToken;
use Lcobucci\JWT\Encoding\JoseEncoder;
use Lcobucci\JWT\Token\Parser;
use Lcobucci\JWT\UnencryptedToken;
use Symfony\Component\HttpFoundation\Response;

class AuthenticateMcpAdmin
{
    public function handle(Request $request, Closure $next): Response
    {
        $bearer = $request->bearerToken();
        $admin = $bearer ? Auth::guard('api')->user() : null;
        $token = $admin instanceof User ? $admin->currentAccessToken() : null;

        if (! $token instanceof AccessToken || ! ConnectorOAuth::acceptsClient($token->oauth_client_id)) {
            return $this->unauthorized($bearer !== null);
        }

        /** @var UnencryptedToken $jwt */
        $jwt = new Parser(new JoseEncoder)->parse(trim($bearer));

        $expiresAt = $jwt->claims()->get('exp');
        if ($jwt->claims()->get('resource') !== ConnectorOAuth::resource() ||
            $jwt->claims()->get('iss') !== ConnectorOAuth::issuer() ||
            ! $expiresAt instanceof DateTimeInterface || $expiresAt <= new DateTimeImmutable) {
            return $this->unauthorized(true);
        }

        if (Gate::forUser($admin)->denies('active-admin')) {
            return response()->json(['message' => 'Administrator access is disabled.'], 403, ['Cache-Control' => 'no-store']);
        }

        if (! in_array(ConnectorOAuth::SCOPE, $token->oauth_scopes, true)) {
            $challenge = ConnectorOAuth::challenge().', error="insufficient_scope", error_description="Authorize MCP access to continue"';
            $id = $request->input('id');

            if ($request->input('jsonrpc') === '2.0' && $request->input('method') === 'tools/call' && (is_int($id) || is_string($id))) {
                return response()->json([
                    'jsonrpc' => '2.0',
                    'id' => $id,
                    'result' => [
                        'content' => [['type' => 'text', 'text' => 'Authorize MCP access to continue.']],
                        'isError' => true,
                        '_meta' => ['mcp/www_authenticate' => [$challenge]],
                    ],
                ], headers: ['Cache-Control' => 'no-store']);
            }

            return response()->json(['message' => 'MCP scope required.'], 403, [
                'WWW-Authenticate' => $challenge,
                'Cache-Control' => 'no-store',
            ]);
        }

        $response = $next($request);
        $response->headers->set('Cache-Control', 'no-store');

        return $response;
    }

    private function unauthorized(bool $hasBearerToken): Response
    {
        $challenge = ConnectorOAuth::challenge();

        if ($hasBearerToken) {
            $challenge .= ', error="invalid_token"';
        }

        return response()->json(['message' => 'OAuth access is required.'], 401, [
            'WWW-Authenticate' => $challenge,
            'Cache-Control' => 'no-store',
        ]);
    }
}
