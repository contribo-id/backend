<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;

class DatabaseSeeder extends Seeder
{
    public function run(): void
    {
        // Hanya konten nyata. Tidak membuat user palsu, karena akun berasal dari login GitHub.
        $this->call(LearningModuleSeeder::class);
    }
}
