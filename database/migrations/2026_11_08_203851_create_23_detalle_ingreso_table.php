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
        Schema::create('detalle_ingreso', function (Blueprint $table) {
            $table->engine = 'InnoDB';
            $table->charset = 'utf8mb4';
            $table->collation = 'utf8mb4_unicode_ci';

            $table->id('id_detalle_ingreso');
            $table->unsignedBigInteger('cantidad');
            $table->foreignId('id_ingreso');
            $table->foreignId('id_lote');
            $table->foreignId('id_unidad_comercial');

            $table->unique(['id_ingreso', 'id_lote', 'id_unidad_comercial'], 'uq_di_lote_unidad');

            $table->foreign(['id_ingreso'], 'fk_di_nota_ingreso')
                ->references(['id_ingreso'])->on('nota_ingreso')
                ->restrictOnDelete()->restrictOnUpdate();

            $table->foreign(['id_lote'], 'fk_di_lote')
                ->references(['id_lote'])->on('lote')
                ->restrictOnDelete()->restrictOnUpdate();

            $table->foreign(['id_unidad_comercial'], 'fk_di_unidad_comercial')
                ->references(['id_unidad_comercial'])->on('unidad_comercial')
                ->restrictOnDelete()->restrictOnUpdate();
        });

        foreach ([
            'ck_di_cantidad_positiva' => '`cantidad` > 0',
        ] as $name => $condition) {
            DB::statement("ALTER TABLE `detalle_ingreso` ADD CONSTRAINT `{$name}` CHECK ({$condition})");
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('detalle_ingreso');
    }
};
