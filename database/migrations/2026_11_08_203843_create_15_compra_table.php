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
        Schema::create('compra', function (Blueprint $table) {
            $table->engine = 'InnoDB';
            $table->charset = 'utf8mb4';
            $table->collation = 'utf8mb4_unicode_ci';

            $table->id('id_compra');
            $table->date('fecha');
            $table->string('estado')->collation('utf8mb4_bin');
            $table->decimal('monto_total', 18, 4);
            $table->string('nro_documento');
            $table->foreignId('id_usuario');
            $table->foreignId('id_proveedor');

            $table->unique(['id_proveedor', 'nro_documento'], 'uq_compra_documento');

            $table->foreign(['id_usuario'], 'fk_compra_usuario')
                ->references(['id_usuario'])->on('usuario')
                ->restrictOnDelete()->restrictOnUpdate();

            $table->foreign(['id_proveedor'], 'fk_compra_proveedor')
                ->references(['id_proveedor'])->on('proveedor')
                ->restrictOnDelete()->restrictOnUpdate();
        });

        foreach ([
            'ck_compra_estado' => 'CHAR_LENGTH(TRIM(`estado`)) > 0',
            'ck_compra_monto_total' => '`monto_total` >= 0',
            'ck_compra_nro_documento' => 'CHAR_LENGTH(TRIM(`nro_documento`)) > 0',
            'ck_compra_estado_valido' => '`estado` IN (\'BORRADOR\', \'CONFIRMADA\', \'CANCELADA\')',
        ] as $name => $condition) {
            DB::statement("ALTER TABLE `compra` ADD CONSTRAINT `{$name}` CHECK ({$condition})");
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('compra');
    }
};
