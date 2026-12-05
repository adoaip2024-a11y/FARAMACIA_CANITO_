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
        Schema::create('tipo_pago', function (Blueprint $table) {
            $table->engine = 'InnoDB';
            $table->charset = 'utf8mb4';
            $table->collation = 'utf8mb4_unicode_ci';

            $table->id('id_tipo_pago');
            $table->string('nombre');
            $table->string('estado')->collation('utf8mb4_bin');
        });

        foreach ([
            'ck_tp_nombre' => 'CHAR_LENGTH(TRIM(`nombre`)) > 0',
            'ck_tp_estado' => 'CHAR_LENGTH(TRIM(`estado`)) > 0',
            'ck_tp_estado_valido' => '`estado` IN (\'ACTIVO\', \'INACTIVO\')',
        ] as $name => $condition) {
            DB::statement("ALTER TABLE `tipo_pago` ADD CONSTRAINT `{$name}` CHECK ({$condition})");
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('tipo_pago');
    }
};
