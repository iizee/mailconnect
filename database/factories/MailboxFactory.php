<?php

namespace Database\Factories;

use App\Models\Domain;
use App\Models\Mailbox;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<Mailbox> */
class MailboxFactory extends Factory
{
    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'domain_id' => Domain::factory(),
            'email' => fn (array $attributes): string => fake()->unique()->userName().'@'.Domain::query()->findOrFail($attributes['domain_id'])->name,
            'source_active' => true,
            'present_on_server' => true,
            'last_seen_at' => now(),
        ];
    }
}
