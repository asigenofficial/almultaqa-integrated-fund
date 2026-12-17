<?php

namespace Database\Factories;

use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Facades\Hash;

/** @extends Factory<User> */
class UserFactory extends Factory
{
    protected static ?string $password;

    public function definition(): array
    {
        return ['name' => fake()->name(), 'username' => fake()->unique()->userName(), 'email' => fake()->unique()->safeEmail(), 'password_hash' => static::$password ??= Hash::make('password'), 'role' => 'moderator', 'status' => 'active', 'token_version' => 1, 'created_at' => now('UTC')->format('Y-m-d H:i:s')];
    }
}
