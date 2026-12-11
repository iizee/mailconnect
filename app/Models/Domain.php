<?php

namespace App\Models;

use Database\Factories\DomainFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Fillable(['name', 'source_active', 'present_on_server', 'last_seen_at'])]
class Domain extends Model
{
    /** @use HasFactory<DomainFactory> */
    use HasFactory;

    protected $attributes = [
        'source_active' => false,
        'ai_enabled' => false,
        'present_on_server' => false,
        'access_revision' => 0,
    ];

    protected function casts(): array
    {
        return [
            'source_active' => 'boolean',
            'ai_enabled' => 'boolean',
            'present_on_server' => 'boolean',
            'last_seen_at' => 'immutable_datetime',
            'access_revision' => 'integer',
        ];
    }

    /** @return HasMany<Mailbox, $this> */
    public function mailboxes(): HasMany
    {
        return $this->hasMany(Mailbox::class);
    }

    public function isAvailable(): bool
    {
        return $this->present_on_server && $this->source_active;
    }

    public function allowsAiAccess(): bool
    {
        return $this->isAvailable() && $this->ai_enabled;
    }
}
