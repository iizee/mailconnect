<?php

namespace App\Mcp\Tools;

use App\Models\User;
use App\Services\AccessSettings;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;

abstract class SetAccessTool extends AdminTool
{
    public function __construct(protected AccessSettings $settings) {}

    public function schema(JsonSchema $schema): array
    {
        return [
            'id' => $schema->integer()->min(1)->required(),
            'enabled' => $schema->boolean()->required(),
        ];
    }

    protected function execute(Request $request, User $admin): ResponseFactory
    {
        $arguments = $request->validate([
            'id' => ['required', 'integer:strict', 'min:1'],
            'enabled' => ['required', 'boolean:strict'],
            ...$this->accessRules(),
        ], [
            'revision.required' => 'Reopen administration settings to load the current version before changing access.',
        ]);

        return Response::structured($this->update($admin, $arguments));
    }

    /** @return array<string, list<string>> */
    abstract protected function accessRules(): array;

    /** @return array<string, mixed> */
    abstract protected function update(User $admin, array $arguments): array;
}
