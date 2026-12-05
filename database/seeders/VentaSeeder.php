<?php

namespace Database\Seeders;

use App\Models\User;
use App\Services\VentaConfirmacionService;
use App\Services\VentaConsultaService;
use App\Support\CanitoFase8Database;
use Illuminate\Database\Seeder;

class VentaSeeder extends Seeder
{
    /**
     * Run the database seeds.
     */
    public function run(): void
    {
        CanitoFase8Database::assertSeederScope();
        $opciones = app(VentaConsultaService::class)->presentaciones('');
        if ($opciones === []) {
            throw new \RuntimeException('Se requiere una presentación de venta ya aprobada y con stock; el seeder no la habilita.');
        }
        $u = $opciones[0];
        app(VentaConfirmacionService::class)->confirmar(['nro_comprobante' => 'F8-DEMO-'.bin2hex(random_bytes(8)), 'id_cliente' => null,
            'detalles' => [['id_unidad_comercial' => $u['id'], 'cantidad' => '1', 'precio_esperado' => $u['precio_unitario']]],
            'pagos' => [['medio' => 'EFECTIVO', 'monto' => $u['precio_unitario'], 'referencia_pago' => null]]], User::findOrFail(1));
    }
}
