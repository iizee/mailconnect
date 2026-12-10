<?php

namespace App\Models;

use Database\Factories\MailboxFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable(['email', 'source_created', 'source_active', 'present_on_server', 'last_seen_at'])]
class Mailbox extends Model
{
    /** @use HasFactory<MailboxFactory> */
    use HasFactory;

    protected $attributes = [
        'source_active' => false,
        'ai_enabled' => false,
        'present_on_server' => false,
    ];

    protected function casts(): array
    {
        return [
            'source_active' => 'boolean',
            'ai_enabled' => 'boolean',
            'present_on_server' => 'boolean',
            'last_seen_at' => 'immutable_datetime',
        ];
    }

    /** @return BelongsTo<Domain, $this> */
    public function domain(): BelongsTo
    {
        return $this->belongsTo(Domain::class);
    }

    public function isAvailable(): bool
    {
        return $this->present_on_server && $this->source_active;
    }

    public function hasEffectiveAiAccess(): bool
    {
        return $this->isAvailable() && $this->ai_enabled && $this->domain?->allowsAiAccess() === true;
    }
}
