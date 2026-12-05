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
        Schema::create('nota_egreso', function (Blueprint $table) {
            $table->engine = 'InnoDB';
            $table->charset = 'utf8mb4';
            $table->collation = 'utf8mb4_unicode_ci';

            $table->id('id_egreso');
            $table->date('fecha');
            $table->time('hora');
            $table->text('motivo');
            $table->text('observacion')->nullable();
            $table->string('estado')->collation('utf8mb4_bin');
            $table->string('nro_doc');
            $table->foreignId('id_usuario');

            $table->unique(['nro_doc'], 'uq_ne_documento');

            $table->foreign(['id_usuario'], 'fk_ne_usuario')
                ->references(['id_usuario'])->on('usuario')
                ->restrictOnDelete()->restrictOnUpdate();
        });

        foreach ([
            'ck_ne_motivo' => 'CHAR_LENGTH(TRIM(`motivo`)) > 0',
            'ck_ne_observacion' => '`observacion` IS NULL OR CHAR_LENGTH(TRIM(`observacion`)) > 0',
            'ck_ne_estado' => 'CHAR_LENGTH(TRIM(`estado`)) > 0',
            'ck_ne_nro_doc' => 'CHAR_LENGTH(TRIM(`nro_doc`)) > 0',
            'ck_ne_estado_valido' => '`estado` IN (\'BORRADOR\', \'CONFIRMADA\', \'CANCELADA\')',
        ] as $name => $condition) {
            DB::statement("ALTER TABLE `nota_egreso` ADD CONSTRAINT `{$name}` CHECK ({$condition})");
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('nota_egreso');
    }
};
