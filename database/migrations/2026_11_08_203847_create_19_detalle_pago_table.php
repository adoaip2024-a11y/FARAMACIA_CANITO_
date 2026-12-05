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
        Schema::create('detalle_pago', function (Blueprint $table) {
            $table->engine = 'InnoDB';
            $table->charset = 'utf8mb4';
            $table->collation = 'utf8mb4_unicode_ci';

            $table->id('id_detalle_pago');
            $table->decimal('monto', 18, 4);
            $table->dateTime('fecha_pago');
            $table->string('referencia_pago')->nullable();
            $table->foreignId('id_tipo_pago');
            $table->foreignId('id_venta');

            $table->foreign(['id_tipo_pago'], 'fk_dp_tipo_pago')
                ->references(['id_tipo_pago'])->on('tipo_pago')
                ->restrictOnDelete()->restrictOnUpdate();

            $table->foreign(['id_venta'], 'fk_dp_venta')
                ->references(['id_venta'])->on('venta')
                ->restrictOnDelete()->restrictOnUpdate();
        });

        foreach ([
            'ck_dp_monto' => '`monto` >= 0',
            'ck_dp_referencia_pago' => '`referencia_pago` IS NULL OR CHAR_LENGTH(TRIM(`referencia_pago`)) > 0',
            'ck_dp_monto_positivo' => '`monto` > 0',
        ] as $name => $condition) {
            DB::statement("ALTER TABLE `detalle_pago` ADD CONSTRAINT `{$name}` CHECK ({$condition})");
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('detalle_pago');
    }
};
