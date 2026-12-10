<?php

namespace App\Mcp\Tools;

use App\Exceptions\AccessSettingsException;
use App\Mcp\OAuth\ConnectorOAuth;
use App\Models\User;
use Illuminate\Support\Facades\Gate;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Tool;

abstract class AdminTool extends Tool
{
    public function toArray(): array
    {
        $securitySchemes = [['type' => 'oauth2', 'scopes' => [ConnectorOAuth::SCOPE]]];
        $this->setMeta('securitySchemes', $securitySchemes);

        return [...parent::toArray(), 'securitySchemes' => $securitySchemes];
    }

    final public function handle(Request $request): Response|ResponseFactory
    {
        $admin = $request->user('api');
        if (! $admin instanceof User || Gate::forUser($admin)->denies('active-admin')) {
            return Response::error('Active administrator access is required.');
        }

        try {
            return $this->execute($request, $admin);
        } catch (AccessSettingsException $exception) {
            return Response::error($exception->getMessage());
        }
    }

    abstract protected function execute(Request $request, User $admin): Response|ResponseFactory;
}
