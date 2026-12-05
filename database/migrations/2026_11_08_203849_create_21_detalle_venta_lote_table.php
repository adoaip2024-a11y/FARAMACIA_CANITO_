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
        Schema::create('detalle_venta_lote', function (Blueprint $table) {
            $table->engine = 'InnoDB';
            $table->charset = 'utf8mb4';
            $table->collation = 'utf8mb4_unicode_ci';

            $table->id('id_detalle_venta_lote');
            $table->unsignedBigInteger('cantidad');
            $table->foreignId('id_detalle_venta');
            $table->foreignId('id_lote');

            $table->unique(['id_detalle_venta', 'id_lote'], 'uq_dvl_detalle_lote');

            $table->foreign(['id_detalle_venta'], 'fk_dvl_detalle_venta')
                ->references(['id_detalle_venta'])->on('detalle_venta')
                ->restrictOnDelete()->restrictOnUpdate();

            $table->foreign(['id_lote'], 'fk_dvl_lote')
                ->references(['id_lote'])->on('lote')
                ->restrictOnDelete()->restrictOnUpdate();
        });

        foreach ([
            'ck_dvl_cantidad_positiva' => '`cantidad` > 0',
        ] as $name => $condition) {
            DB::statement("ALTER TABLE `detalle_venta_lote` ADD CONSTRAINT `{$name}` CHECK ({$condition})");
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('detalle_venta_lote');
    }
};
