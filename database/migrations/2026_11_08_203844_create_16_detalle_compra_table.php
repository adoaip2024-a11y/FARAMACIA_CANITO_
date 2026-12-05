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
        Schema::create('detalle_compra', function (Blueprint $table) {
            $table->engine = 'InnoDB';
            $table->charset = 'utf8mb4';
            $table->collation = 'utf8mb4_unicode_ci';

            $table->id('id_detalle_compra');
            $table->unsignedBigInteger('cantidad');
            $table->decimal('costo_unitario', 18, 4);
            $table->decimal('subtotal', 18, 4);
            $table->foreignId('id_compra');
            $table->foreignId('id_unidad_comercial');

            $table->foreign(['id_compra'], 'fk_dc_compra')
                ->references(['id_compra'])->on('compra')
                ->restrictOnDelete()->restrictOnUpdate();

            $table->foreign(['id_unidad_comercial'], 'fk_dc_unidad_comercial')
                ->references(['id_unidad_comercial'])->on('unidad_comercial')
                ->restrictOnDelete()->restrictOnUpdate();
        });

        foreach ([
            'ck_dc_costo_unitario' => '`costo_unitario` >= 0',
            'ck_dc_subtotal' => '`subtotal` >= 0',
            'ck_dc_cantidad_positiva' => '`cantidad` > 0',
            'ck_dc_subtotal_exacto' => '`subtotal` = `cantidad` * `costo_unitario`',
        ] as $name => $condition) {
            DB::statement("ALTER TABLE `detalle_compra` ADD CONSTRAINT `{$name}` CHECK ({$condition})");
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('detalle_compra');
    }
};
