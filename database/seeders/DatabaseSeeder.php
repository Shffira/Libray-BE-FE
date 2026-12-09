<?php

namespace Database\Seeders;

use App\Models\User;
use Illuminate\Database\Seeder;

class DatabaseSeeder extends Seeder
{
    public function run(): void
    {
        // Akun demo: mei@library.test / password123
        User::firstOrCreate(
            ['email' => 'mei@library.test'],
            ['name' => 'Mei', 'password' => 'password123']
        );

        $this->call(BookSeeder::class);
    }
}
