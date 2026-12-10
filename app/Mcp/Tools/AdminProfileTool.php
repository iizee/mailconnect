<?php

namespace App\Mcp\Tools;

use App\Models\User;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;

abstract class AdminProfileTool extends AdminTool
{
    public function outputSchema(JsonSchema $schema): array
    {
        return ['displayName' => $schema->string()->required()];
    }

    protected function execute(Request $request, User $admin): ResponseFactory
    {
        return Response::structured(['displayName' => $admin->name]);
    }
}
