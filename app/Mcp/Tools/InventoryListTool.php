<?php

namespace App\Mcp\Tools;

use App\Services\AccessSettings;
use Illuminate\Contracts\JsonSchema\JsonSchema;

abstract class InventoryListTool extends AdminTool
{
    public function __construct(protected AccessSettings $settings) {}

    public function schema(JsonSchema $schema): array
    {
        return [
            'page' => $schema->integer()->min(1)->max(AccessSettings::MAX_PAGE)->default(1),
            'limit' => $schema->integer()->min(1)->max(AccessSettings::MAX_LIMIT)->default(AccessSettings::DEFAULT_LIMIT),
        ];
    }

    /** @return array<string, list<string>> */
    protected function paginationRules(): array
    {
        return [
            'page' => ['sometimes', 'integer:strict', 'min:1', 'max:'.AccessSettings::MAX_PAGE],
            'limit' => ['sometimes', 'integer:strict', 'min:1', 'max:'.AccessSettings::MAX_LIMIT],
        ];
    }
}
