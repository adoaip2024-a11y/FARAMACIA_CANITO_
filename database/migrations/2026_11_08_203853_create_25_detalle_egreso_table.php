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
        Schema::create('detalle_egreso', function (Blueprint $table) {
            $table->engine = 'InnoDB';
            $table->charset = 'utf8mb4';
            $table->collation = 'utf8mb4_unicode_ci';

            $table->id('id_detalle_egreso');
            $table->unsignedBigInteger('cantidad');
            $table->foreignId('id_egreso');
            $table->foreignId('id_lote');
            $table->foreignId('id_unidad_comercial');

            $table->unique(['id_egreso', 'id_lote', 'id_unidad_comercial'], 'uq_de_lote_unidad');

            $table->foreign(['id_egreso'], 'fk_de_nota_egreso')
                ->references(['id_egreso'])->on('nota_egreso')
                ->restrictOnDelete()->restrictOnUpdate();

            $table->foreign(['id_lote'], 'fk_de_lote')
                ->references(['id_lote'])->on('lote')
                ->restrictOnDelete()->restrictOnUpdate();

            $table->foreign(['id_unidad_comercial'], 'fk_de_unidad_comercial')
                ->references(['id_unidad_comercial'])->on('unidad_comercial')
                ->restrictOnDelete()->restrictOnUpdate();
        });

        foreach ([
            'ck_de_cantidad_positiva' => '`cantidad` > 0',
        ] as $name => $condition) {
            DB::statement("ALTER TABLE `detalle_egreso` ADD CONSTRAINT `{$name}` CHECK ({$condition})");
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('detalle_egreso');
    }
};
