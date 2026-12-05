<?php

namespace Database\Seeders;

use App\Models\TipoPago;
use App\Services\VentaPagoService;
use App\Support\CanitoFase8Database;
use Illuminate\Database\Seeder;

class TipoPagoSeeder extends Seeder
{
    /**
     * Run the database seeds.
     */
    public function run(): void
    {
        CanitoFase8Database::assertSeederScope();
        (new TipoPago)->getConnection()->transaction(static function (): void {
            foreach (VentaPagoService::MEDIOS as $nombre) {
                $existentes = TipoPago::query()->whereRaw('UPPER(TRIM(nombre)) = ?', [$nombre])->get();
                if ($existentes->count() > 1) {
                    throw new \RuntimeException('Catálogo de pagos ambiguo; no se modifica.');
                }
                if ($existentes->isEmpty()) {
                    $tipo = new TipoPago;
                    $tipo->fill(['nombre' => $nombre, 'estado' => 'ACTIVO']);
                    if (! $tipo->save()) {
                        throw new \RuntimeException('No se pudo preparar el método de pago de prueba.');
                    }
                }
            }
        });
    }
}
