<?php

namespace Database\Seeders;

use App\Models\Proveedor;
use App\Models\User;
use App\Services\CompraConsultaService;
use App\Services\CompraRegistroService;
use App\Support\CanitoFase7Database;
use Illuminate\Database\Seeder;
use RuntimeException;

class CompraSeeder extends Seeder
{
    /**
     * Run the database seeds.
     */
    public function run(): void
    {
        CanitoFase7Database::assertSeederScope();
        $opciones = app(CompraConsultaService::class)->presentaciones('');
        if ($opciones === []) {
            throw new RuntimeException('El fixture requiere una presentación de compra ya aprobada; el seeder no la habilita.');
        }
        $proveedor = Proveedor::factory()->create();
        app(CompraRegistroService::class)->registrar(['fecha' => '2026-11-28', 'id_proveedor' => $proveedor->getKey(),
            'nro_documento' => 'F7-DEMO-'.bin2hex(random_bytes(6)),
            'detalles' => [['id_unidad_comercial' => $opciones[0]['id'], 'cantidad' => '1', 'costo_unitario' => '1.0000']]], User::findOrFail(1));
    }
}
