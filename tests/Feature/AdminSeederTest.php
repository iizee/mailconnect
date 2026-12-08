<?php

use App\Models\User;
use Database\Seeders\AdminSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;

uses(RefreshDatabase::class);

test('the admin seeder provisions one active administrator and preserves credentials and status on rerun', function () {
    $password = 'Seed test passphrase! 2026';

    config(['admin.seed' => [
        'name' => 'Test Administrator',
        'email' => 'ADMIN@example.test',
        'password' => $password,
    ]]);

    $this->seed(AdminSeeder::class);

    $admin = User::sole();
    expect($admin->email)->toBe('admin@example.test')
        ->and($admin->name)->toBe('Test Administrator')
        ->and($admin->is_active)->toBeTrue()
        ->and($admin->password)->not->toBe($password)
        ->and(Hash::check($password, $admin->password))->toBeTrue();

    $originalHash = $admin->password;
    $admin->forceFill(['is_active' => false])->save();
    config(['admin.seed.password' => 'Different test passphrase! 2026']);

    $this->seed(AdminSeeder::class);

    $this->assertDatabaseCount('users', 1);
    expect($admin->refresh()->password)->toBe($originalHash)
        ->and($admin->is_active)->toBeFalse();
});

test('the admin seeder refuses placeholder values and weak credentials', function (array $overrides) {
    config(['admin.seed' => array_replace([
        'name' => 'Test Administrator',
        'email' => 'admin@example.test',
        'password' => 'Seed test passphrase! 2026',
    ], $overrides)]);

    expect(fn () => $this->seed(AdminSeeder::class))->toThrow(InvalidArgumentException::class);
    $this->assertDatabaseCount('users', 0);
})->with([
    'placeholder name' => [['name' => 'CHANGE_ME']],
    'placeholder email' => [['email' => 'CHANGE_ME']],
    'placeholder password' => [['password' => 'CHANGE_ME']],
    'weak password' => [['password' => 'weak']],
    'oversized bcrypt password' => [['password' => str_repeat('Aa1!', 19)]],
]);

test('the default seeder creates no sample account', function () {
    $this->seed();

    $this->assertDatabaseCount('users', 0);
});
