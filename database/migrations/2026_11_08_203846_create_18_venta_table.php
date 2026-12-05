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
        Schema::create('venta', function (Blueprint $table) {
            $table->engine = 'InnoDB';
            $table->charset = 'utf8mb4';
            $table->collation = 'utf8mb4_unicode_ci';

            $table->id('id_venta');
            $table->date('fecha');
            $table->decimal('monto_total', 18, 4);
            $table->time('hora');
            $table->string('nro_comprobante');
            $table->string('estado')->collation('utf8mb4_bin');
            $table->foreignId('id_usuario');
            $table->foreignId('id_cliente');

            $table->unique(['nro_comprobante'], 'uq_venta_comprobante');

            $table->foreign(['id_usuario'], 'fk_venta_usuario')
                ->references(['id_usuario'])->on('usuario')
                ->restrictOnDelete()->restrictOnUpdate();

            $table->foreign(['id_cliente'], 'fk_venta_cliente')
                ->references(['id_cliente'])->on('cliente')
                ->restrictOnDelete()->restrictOnUpdate();
        });

        foreach ([
            'ck_venta_monto_total' => '`monto_total` >= 0',
            'ck_venta_nro_comprobante' => 'CHAR_LENGTH(TRIM(`nro_comprobante`)) > 0',
            'ck_venta_estado' => 'CHAR_LENGTH(TRIM(`estado`)) > 0',
            'ck_venta_estado_valido' => '`estado` IN (\'BORRADOR\', \'CONFIRMADA\', \'CANCELADA\')',
            'ck_venta_total_positivo' => '`monto_total` > 0',
        ] as $name => $condition) {
            DB::statement("ALTER TABLE `venta` ADD CONSTRAINT `{$name}` CHECK ({$condition})");
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('venta');
    }
};
