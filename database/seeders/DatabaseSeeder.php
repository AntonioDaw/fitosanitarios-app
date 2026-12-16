<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;

class DatabaseSeeder extends Seeder
{
    /**
     * Seed the application's database.
     */
    public function run(): void
    {
        $this->call(InventarioDemoSeeder::class);

        if (getenv('INVENTORY_DEMO_PASSWORD_FILE') !== false) {
            $this->call(InventarioDemoAccesoSeeder::class);
        }
    }
}
