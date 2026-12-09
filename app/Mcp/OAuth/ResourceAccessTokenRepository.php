<?php

namespace App\Mcp\OAuth;

use App\Models\User;
use Illuminate\Support\Facades\Gate;
use Laravel\Passport\Bridge\AccessTokenRepository;
use League\OAuth2\Server\Entities\AccessTokenEntityInterface;
use League\OAuth2\Server\Entities\ClientEntityInterface;
use League\OAuth2\Server\Exception\OAuthServerException;

class ResourceAccessTokenRepository extends AccessTokenRepository
{
    public function getNewToken(
        ClientEntityInterface $clientEntity,
        array $scopes,
        ?string $userIdentifier = null,
    ): AccessTokenEntityInterface {
        $admin = $userIdentifier === null ? null : User::find($userIdentifier);

        if (! ConnectorOAuth::acceptsClient($clientEntity->getIdentifier()) ||
            ! $admin || Gate::forUser($admin)->denies('active-admin')) {
            throw OAuthServerException::invalidGrant();
        }

        return parent::getNewToken($clientEntity, $scopes, $userIdentifier);
    }
}
