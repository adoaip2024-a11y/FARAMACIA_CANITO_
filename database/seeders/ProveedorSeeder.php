<?php

namespace Database\Seeders;

use App\Models\Proveedor;
use App\Support\CanitoFase7Database;
use Illuminate\Database\Seeder;

class ProveedorSeeder extends Seeder
{
    /**
     * Run the database seeds.
     */
    public function run(): void
    {
        CanitoFase7Database::assertSeederScope();
        Proveedor::factory()->count(3)->create();
    }
}
