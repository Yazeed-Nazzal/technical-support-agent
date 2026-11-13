<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;

class DatabaseSeeder extends Seeder
{
    /** Install the explicitly development-only student support training fixtures. */
    public function run(): void
    {
        $this->call(TrainingDatabaseSeeder::class);
    }
}
