<?php

namespace App\Mcp\Tools;

use App\Mcp\OAuth\ConnectorOAuth;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Tool;

abstract class AdminProfileTool extends Tool
{
    public function toArray(): array
    {
        $securitySchemes = [['type' => 'oauth2', 'scopes' => [ConnectorOAuth::SCOPE]]];
        $this->setMeta('securitySchemes', $securitySchemes);

        return [...parent::toArray(), 'securitySchemes' => $securitySchemes];
    }

    public function outputSchema(JsonSchema $schema): array
    {
        return ['displayName' => $schema->string()->required()];
    }

    public function handle(Request $request): ResponseFactory
    {
        return Response::structured(['displayName' => $request->user('api')->name]);
    }
}
