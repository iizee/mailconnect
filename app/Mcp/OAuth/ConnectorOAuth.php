<?php

namespace App\Mcp\OAuth;

use Laravel\Mcp\Server\Registrar;

final class ConnectorOAuth
{
    public const SCOPE = Registrar::OAUTH_SCOPE;

    public static function issuer(): string
    {
        return rtrim(config('app.url'), '/');
    }

    public static function resource(): string
    {
        return self::issuer().'/mcp';
    }

    public static function challenge(): string
    {
        return 'Bearer resource_metadata="'.self::issuer().'/.well-known/oauth-protected-resource/mcp", scope="'.self::SCOPE.'"';
    }

    public static function acceptsClient(?string $clientId): bool
    {
        $configuredClient = config('mcp.client_id');

        return is_string($configuredClient) && $configuredClient !== '' && $clientId === $configuredClient;
    }
}
