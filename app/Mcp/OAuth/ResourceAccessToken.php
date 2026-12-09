<?php

namespace App\Mcp\OAuth;

use DateTimeImmutable;
use Laravel\Passport\Bridge\AccessToken;
use League\OAuth2\Server\Entities\Traits\AccessTokenTrait;

class ResourceAccessToken extends AccessToken
{
    use AccessTokenTrait;

    public function toString(): string
    {
        $this->initJwtConfiguration();
        $now = new DateTimeImmutable;

        return $this->jwtConfiguration->builder()
            ->issuedBy(ConnectorOAuth::issuer())
            ->permittedFor($this->getClient()->getIdentifier())
            ->withClaim('resource', ConnectorOAuth::resource())
            ->identifiedBy($this->getIdentifier())
            ->issuedAt($now)
            ->canOnlyBeUsedAfter($now)
            ->expiresAt($this->getExpiryDateTime())
            ->relatedTo($this->getSubjectIdentifier())
            ->withClaim('scopes', $this->getScopes())
            ->getToken($this->jwtConfiguration->signer(), $this->jwtConfiguration->signingKey())
            ->toString();
    }
}
