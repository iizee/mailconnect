<?php

namespace Database\Seeders;

use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rules\Password;
use InvalidArgumentException;

class AdminSeeder extends Seeder
{
    /**
     * Run the database seeds.
     */
    public function run(): void
    {
        $admin = Validator::make(config('admin.seed'), [
            'name' => ['required', 'string', 'max:255', 'not_in:CHANGE_ME'],
            'email' => ['required', 'string', 'email', 'max:254', 'not_in:CHANGE_ME'],
            'password' => ['required', 'string', 'max:72', 'not_in:CHANGE_ME', Password::min(12)->letters()->mixedCase()->numbers()->symbols()],
        ]);

        if ($admin->fails()) {
            throw new InvalidArgumentException('Set ADMIN_SEED_NAME, ADMIN_SEED_EMAIL and a strong ADMIN_SEED_PASSWORD before seeding.');
        }

        $credentials = $admin->validated();
        $password = $credentials['password'];

        if (strlen($password) > 72 || str_contains($password, "\0")) {
            throw new InvalidArgumentException('ADMIN_SEED_PASSWORD must fit within 72 bytes and contain no null bytes.');
        }

        $user = User::unguarded(fn(): User => User::query()->firstOrCreate(
            ['email' => Str::lower(trim($credentials['email']))],
            ['name' => trim($credentials['name']), 'password' => $password, 'is_active' => true, 'email_verified_at' => now()],
        ));

        if ($user->wasRecentlyCreated) {
            Log::info('Administrator provisioned.', ['user_id' => $user->id]);
        }
    }
}
