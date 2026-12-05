<?php

namespace Database\Seeders;

use App\Models\Cliente;
use App\Services\ClienteVentaService;
use App\Support\CanitoFase8Database;
use Illuminate\Database\Seeder;

class ClienteSeeder extends Seeder
{
    /**
     * Run the database seeds.
     */
    public function run(): void
    {
        CanitoFase8Database::assertSeederScope();
        (new Cliente)->getConnection()->transaction(static fn () => app(ClienteVentaService::class)->resolver(null));
    }
}
