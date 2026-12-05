<?php

namespace Database\Seeders;

use App\Support\CanitoFase7Database;
use Illuminate\Database\Seeder;

class DetalleCompraSeeder extends Seeder
{
    /**
     * Run the database seeds.
     */
    public function run(): void
    {
        CanitoFase7Database::assertSeederScope();
        $this->call(CompraSeeder::class);
    }
}
