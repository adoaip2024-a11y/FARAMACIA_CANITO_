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
        Schema::create('detalle_venta', function (Blueprint $table) {
            $table->engine = 'InnoDB';
            $table->charset = 'utf8mb4';
            $table->collation = 'utf8mb4_unicode_ci';

            $table->id('id_detalle_venta');
            $table->unsignedBigInteger('cantidad');
            $table->decimal('precio_unitario', 18, 4);
            $table->decimal('subtotal', 18, 4);
            $table->foreignId('id_venta');
            $table->foreignId('id_unidad_comercial');

            $table->foreign(['id_venta'], 'fk_dv_venta')
                ->references(['id_venta'])->on('venta')
                ->restrictOnDelete()->restrictOnUpdate();

            $table->foreign(['id_unidad_comercial'], 'fk_dv_unidad_comercial')
                ->references(['id_unidad_comercial'])->on('unidad_comercial')
                ->restrictOnDelete()->restrictOnUpdate();
        });

        foreach ([
            'ck_dv_precio_unitario' => '`precio_unitario` >= 0',
            'ck_dv_subtotal' => '`subtotal` >= 0',
            'ck_dv_cantidad_positiva' => '`cantidad` > 0',
            'ck_dv_precio_positivo' => '`precio_unitario` > 0',
            'ck_dv_subtotal_exacto' => '`subtotal` = `cantidad` * `precio_unitario`',
        ] as $name => $condition) {
            DB::statement("ALTER TABLE `detalle_venta` ADD CONSTRAINT `{$name}` CHECK ({$condition})");
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('detalle_venta');
    }
};
