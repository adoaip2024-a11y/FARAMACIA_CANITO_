<?php

namespace Database\Seeders;

use App\Support\CanitoFase8Database;
use Illuminate\Database\Seeder;

class DetallePagoSeeder extends Seeder
{
    /**
     * Run the database seeds.
     */
    public function run(): void
    {
        CanitoFase8Database::assertSeederScope();
        $this->call(VentaSeeder::class);
    }
}
