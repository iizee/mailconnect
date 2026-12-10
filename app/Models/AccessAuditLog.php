<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

#[Fillable(['actor_user_id', 'action', 'target_type', 'target_id', 'old_value', 'new_value', 'created_at'])]
class AccessAuditLog extends Model
{
    public $timestamps = false;

    protected function casts(): array
    {
        return ['old_value' => 'array', 'new_value' => 'array', 'created_at' => 'immutable_datetime'];
    }

    public static function record(
        User $actor,
        string $action,
        string $targetType,
        int $targetId,
        bool|string|null $oldValue,
        bool|string|null $newValue,
    ): void {
        self::query()->create([
            'actor_user_id' => $actor->id,
            'action' => $action,
            'target_type' => $targetType,
            'target_id' => $targetId,
            'old_value' => ['value' => $oldValue],
            'new_value' => ['value' => $newValue],
            'created_at' => now(),
        ]);
    }
}
