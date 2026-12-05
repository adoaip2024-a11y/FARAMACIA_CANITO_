<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('lote', function (Blueprint $table) {
            $table->engine = 'InnoDB';
            $table->charset = 'utf8mb4';
            $table->collation = 'utf8mb4_unicode_ci';

            $table->id('id_lote');
            $table->string('codigo_lote');
            $table->date('fecha_fabricacion')->nullable();
            $table->date('fecha_vencimiento')->nullable();
            $table->unsignedBigInteger('cantidad_disponible');
            $table->unsignedBigInteger('cantidad_inicial');
            $table->string('estado')->collation('utf8mb4_bin');
            $table->foreignId('id_detalle_compra')->nullable();
            $table->foreignId('id_posicion');
            $table->foreignId('id_producto');

            $table->unique(['id_lote', 'id_producto'], 'uq_lote_producto');

            $table->foreign(['id_detalle_compra'], 'fk_lote_detalle_compra')
                ->references(['id_detalle_compra'])->on('detalle_compra')
                ->restrictOnDelete()->restrictOnUpdate();

            $table->foreign(['id_posicion'], 'fk_lote_posicion')
                ->references(['id_posicion'])->on('posicion')
                ->restrictOnDelete()->restrictOnUpdate();

            $table->foreign(['id_producto'], 'fk_lote_producto')
                ->references(['id_producto'])->on('producto')
                ->restrictOnDelete()->restrictOnUpdate();
        });

        foreach ([
            'ck_lote_codigo_lote' => 'CHAR_LENGTH(TRIM(`codigo_lote`)) > 0',
            'ck_lote_estado' => 'CHAR_LENGTH(TRIM(`estado`)) > 0',
            'ck_lote_estado_valido' => '`estado` IN (\'PENDIENTE\', \'ACTIVO\', \'BLOQUEADO\', \'CANCELADO\')',
            'ck_lote_cantidad_inicial' => '`cantidad_inicial` > 0',
            'ck_lote_cantidad_disponible' => '`cantidad_disponible` >= 0',
            'ck_lote_sin_stock' => '`estado` NOT IN (\'PENDIENTE\', \'CANCELADO\') OR `cantidad_disponible` = 0',
            'ck_lote_fechas' => '`fecha_fabricacion` IS NULL OR `fecha_vencimiento` IS NULL OR `fecha_fabricacion` <= `fecha_vencimiento`',
        ] as $name => $condition) {
            DB::statement("ALTER TABLE `lote` ADD CONSTRAINT `{$name}` CHECK ({$condition})");
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('lote');
    }
};
