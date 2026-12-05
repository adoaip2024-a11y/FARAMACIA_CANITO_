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
        Schema::create('unidad_comercial', function (Blueprint $table) {
            $table->engine = 'InnoDB';
            $table->charset = 'utf8mb4';
            $table->collation = 'utf8mb4_unicode_ci';

            $table->id('id_unidad_comercial');
            $table->string('nombre');
            $table->string('sigla');
            $table->text('descripcion')->nullable();
            $table->string('estado')->collation('utf8mb4_bin');
            $table->unsignedBigInteger('factor_conversion_base');
            $table->boolean('es_unidad_base');
            $table->decimal('precio_venta', 18, 4)->nullable();
            $table->boolean('habilitada_compra');
            $table->boolean('habilitada_venta');
            $table->string('cod_barra')->nullable()->collation('utf8mb4_bin');
            $table->foreignId('id_producto');
            $table->foreignId('id_unidad_fraccionamiento')->nullable();
            $table->unsignedBigInteger('producto_base_unico')->nullable()->storedAs('CASE WHEN `es_unidad_base` = 1 THEN `id_producto` ELSE NULL END');

            $table->unique(['cod_barra'], 'uq_uc_cod_barra');
            $table->unique(['producto_base_unico'], 'uq_uc_base');
            $table->unique(['id_unidad_comercial', 'id_producto'], 'uq_uc_producto');

            $table->foreign(['id_producto'], 'fk_uc_producto')
                ->references(['id_producto'])->on('producto')
                ->restrictOnDelete()->restrictOnUpdate();

            $table->foreign(['id_unidad_fraccionamiento', 'id_producto'], 'fk_uc_fraccionamiento')
                ->references(['id_unidad_comercial', 'id_producto'])->on('unidad_comercial')
                ->restrictOnDelete()->restrictOnUpdate();
        });

        foreach ([
            'ck_uc_nombre' => 'CHAR_LENGTH(TRIM(`nombre`)) > 0',
            'ck_uc_sigla' => 'CHAR_LENGTH(TRIM(`sigla`)) > 0',
            'ck_uc_descripcion' => '`descripcion` IS NULL OR CHAR_LENGTH(TRIM(`descripcion`)) > 0',
            'ck_uc_estado' => 'CHAR_LENGTH(TRIM(`estado`)) > 0',
            'ck_uc_es_unidad_base' => '`es_unidad_base` IN (0, 1)',
            'ck_uc_precio_venta' => '`precio_venta` IS NULL OR `precio_venta` >= 0',
            'ck_uc_habilitada_compra' => '`habilitada_compra` IN (0, 1)',
            'ck_uc_habilitada_venta' => '`habilitada_venta` IN (0, 1)',
            'ck_uc_cod_barra' => '`cod_barra` IS NULL OR CHAR_LENGTH(TRIM(`cod_barra`)) > 0',
            'ck_uc_estado_valido' => '`estado` IN (\'ACTIVO\', \'INACTIVO\')',
            'ck_uc_factor' => '`factor_conversion_base` >= 1',
            'ck_uc_base_fraccionamiento' => '(`es_unidad_base` = 1 AND `factor_conversion_base` = 1 AND `id_unidad_fraccionamiento` IS NULL) OR (`es_unidad_base` = 0 AND `id_unidad_fraccionamiento` IS NOT NULL)',
            'ck_uc_precio_habilitado' => '`habilitada_venta` = 0 OR (`precio_venta` IS NOT NULL AND `precio_venta` > 0)',
        ] as $name => $condition) {
            DB::statement("ALTER TABLE `unidad_comercial` ADD CONSTRAINT `{$name}` CHECK ({$condition})");
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('unidad_comercial');
    }
};
