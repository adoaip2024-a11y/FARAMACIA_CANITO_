<?php

namespace App\Console\Commands;

use App\Models\Producto;
use App\Models\UnidadComercial;
use App\Services\PoliticaPresentacionAlmacenService;
use App\Services\PoliticaPresentacionAprobacionService;
use Illuminate\Console\Command;
use Illuminate\Validation\ValidationException;
use RuntimeException;

/** Muestra y aprueba la política de presentaciones de esta instalación. Solo lee la base de datos. */
class PoliticaPresentacionesCommand extends Command
{
    /** @var array<string, list<string>> */
    private const OPERACIONES = [
        'compra y venta' => ['compra', 'venta'],
        'solo compra' => ['compra'],
        'solo venta' => ['venta'],
        'no aprobar' => [],
    ];

    protected $signature = 'presentaciones:politica
        {--aprobar : Pregunta por las presentaciones pendientes y guarda las aprobaciones}
        {--revisar : Con --aprobar, vuelve a preguntar también por las presentaciones ya aprobadas}';

    protected $description = 'Muestra y aprueba la política de presentaciones de esta instalación. Solo lee la base de datos.';

    public function handle(PoliticaPresentacionAprobacionService $aprobacion, PoliticaPresentacionAlmacenService $almacen): int
    {
        try {
            $identidad = $aprobacion->identidad();
            $politica = $almacen->leer();
            $revision = $aprobacion->revisar($politica, $identidad);
        } catch (RuntimeException $error) {
            $this->error($error->getMessage());

            return self::FAILURE;
        }
        $this->line('Instalación: '.$identidad['host'].':'.$identidad['port'].' · base '.$identidad['database'].' · server_id '.$identidad['server_id']);
        $this->line('Aprobaciones: '.($almacen->enArchivo() ? $almacen->ruta() : 'config/presentaciones.php (hasta la primera aprobación)').' · versión '.$politica['version']);
        if ($almacen->danado()) {
            $this->warn('El archivo de aprobaciones está dañado: ninguna presentación queda aprobada hasta restaurarlo desde un respaldo.');
        }
        $this->mostrar($revision);

        if (! $this->option('aprobar')) {
            $this->newLine();
            $this->line('Para aprobar las pendientes ejecuta: php artisan presentaciones:politica --aprobar');

            return self::SUCCESS;
        }
        if (! $this->input->isInteractive()) {
            $this->error('--aprobar necesita que respondas preguntas. Ejecútalo en PowerShell sin --no-interaction.');

            return self::FAILURE;
        }

        $productos = $aprobacion->productosAprobados($politica, $identidad);
        $cambios = [];
        $preguntados = 0;
        foreach ($revision as $item) {
            $producto = $item['producto'];
            $pendientes = array_filter($item['presentaciones'], static fn (array $fila): bool => $fila['estado'] !== 'aprobada');
            if ($pendientes === [] && ! $this->option('revisar')) {
                continue;
            }
            $this->newLine();
            $this->line('<options=bold>'.$this->nombre($producto).'</> · producto '.$producto->getKey());
            if ($item['base'] === null) {
                $this->warn('No tiene unidad base registrada. Corrígelo en Catálogo; se omite por ahora.');

                continue;
            }
            $preguntados++;
            $anterior = $productos[$producto->getKey()]['tipo_envase_primario'] ?? null;
            $envase = $this->choice('Tipo de envase primario', ['omitir', ...PoliticaPresentacionAprobacionService::ENVASES],
                in_array($anterior, PoliticaPresentacionAprobacionService::ENVASES, true) ? $anterior : 'omitir');
            if ($envase === 'omitir') {
                continue;
            }
            $reglas = [];
            foreach ($item['presentaciones'] as $fila) {
                $unidad = $fila['unidad'];
                $respuesta = $this->choice('Operaciones de "'.$unidad->nombre.'" ('.$this->detalle($unidad, $item['presentaciones']).')',
                    array_keys(self::OPERACIONES), $this->opcionActual($fila));
                if (self::OPERACIONES[$respuesta] !== []) {
                    $reglas[$unidad->getKey()] = $aprobacion->reglaPresentacion($unidad, self::OPERACIONES[$respuesta]);
                }
            }
            $cambios[$producto->getKey()] = $reglas === [] ? null : $aprobacion->reglaProducto($producto, $item['base'], $envase, $reglas);
        }

        $this->newLine();
        if ($cambios === []) {
            $this->info($preguntados === 0 ? 'No hay presentaciones pendientes por aprobar. El archivo no cambió.' : 'No aprobaste ningún producto. El archivo no cambió.');

            return self::SUCCESS;
        }
        if ($aprobacion->aplicar($politica, $identidad, $cambios)['entornos'] === $politica['entornos'] && $almacen->enArchivo()) {
            $this->info('Las respuestas coinciden con la política actual. El archivo no cambió.');

            return self::SUCCESS;
        }
        if (! $this->confirm('¿Guardar estas aprobaciones?', false)) {
            $this->line('Cancelado. El archivo no cambió.');

            return self::SUCCESS;
        }
        try {
            $nueva = $almacen->guardar(fn (array $vigente): array => $aprobacion->aplicar($vigente, $identidad, $cambios));
        } catch (ValidationException $error) {
            $this->error(implode(' ', $error->validator->errors()->all()));

            return self::FAILURE;
        }

        $this->info('Aprobaciones guardadas (versión '.$nueva['version'].'). Ya se aplican en el sistema.');
        $this->mostrar($aprobacion->revisar($nueva, $identidad));
        $this->newLine();
        $this->line('Siguiente paso: en Catálogo abre cada presentación aprobada, ponla en ACTIVO y marca "Habilitada para compra" o "Habilitada para venta". La venta además necesita precio.');

        return self::SUCCESS;
    }

    /** @param list<array{producto: Producto, base: ?UnidadComercial, presentaciones: list<array{unidad: UnidadComercial, estado: string, operaciones: list<string>}>}> $revision */
    private function mostrar(array $revision): void
    {
        $filas = [];
        $conteo = ['aprobada' => 0, 'pendiente' => 0, 'desactualizada' => 0];
        foreach ($revision as $item) {
            foreach ($item['presentaciones'] as $indice => $fila) {
                $unidad = $fila['unidad'];
                $conteo[$fila['estado']]++;
                $filas[] = [
                    $indice === 0 ? $this->nombre($item['producto']).' (#'.$item['producto']->getKey().')' : '',
                    $unidad->nombre.' (#'.$unidad->getKey().')',
                    $this->detalle($unidad, $item['presentaciones']),
                    match ($fila['estado']) {
                        'aprobada' => 'aprobada: '.implode(', ', $fila['operaciones']),
                        'desactualizada' => 'desactualizada: vuelve a aprobarla',
                        default => 'pendiente',
                    },
                    $unidad->estado.($unidad->habilitada_compra ? ' · compra' : '').($unidad->habilitada_venta ? ' · venta' : ''),
                ];
            }
        }
        $this->newLine();
        if ($filas === []) {
            $this->line('No hay productos activos.');

            return;
        }
        $this->table(['Producto', 'Presentación', 'Contenido', 'Política', 'Catálogo'], $filas);
        $this->line($conteo['aprobada'].' aprobadas · '.$conteo['pendiente'].' pendientes · '.$conteo['desactualizada'].' desactualizadas');
    }

    private function nombre(Producto $producto): string
    {
        return trim($producto->nombre.' '.$producto->concentracion);
    }

    /** @param list<array{unidad: UnidadComercial}> $presentaciones */
    private function detalle(UnidadComercial $unidad, array $presentaciones): string
    {
        if ($unidad->es_unidad_base) {
            return 'unidad base';
        }
        $destino = null;
        foreach ($presentaciones as $fila) {
            if ((string) $fila['unidad']->getKey() === (string) $unidad->id_unidad_fraccionamiento) {
                $destino = $fila['unidad']->nombre;
            }
        }

        return $unidad->factor_conversion_base.' unidades base'.($destino === null ? '' : ' · se abre en '.$destino);
    }

    /** @param array{estado: string, operaciones: list<string>} $fila */
    private function opcionActual(array $fila): string
    {
        if ($fila['estado'] !== 'aprobada') {
            return 'compra y venta';
        }

        return array_search($fila['operaciones'], self::OPERACIONES, true) ?: 'compra y venta';
    }
}
