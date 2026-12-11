<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class AppSetting extends Model
{
    public const int GLOBAL_ID = 1;

    public $incrementing = false;

    protected function casts(): array
    {
        return ['inventory_synced_at' => 'immutable_datetime'];
    }

    public static function shared(bool $lockForUpdate = false): self
    {
        return self::query()->when($lockForUpdate, fn ($query) => $query->lockForUpdate())->findOrFail(self::GLOBAL_ID);
    }

    public function hasUsableInventory(): bool
    {
        return $this->inventory_synced_at !== null && $this->inventory_error === null;
    }

    /** @return array{status: string, last_synced_at: ?string, error: ?string} */
    public function inventoryStatus(): array
    {
        return [
            'status' => match (true) {
                $this->inventory_error !== null => 'stale',
                $this->inventory_synced_at !== null => 'fresh',
                default => 'never_synced',
            },
            'last_synced_at' => $this->inventory_synced_at?->toISOString(),
            'error' => $this->inventory_error,
        ];
    }
}
