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
        Schema::create('nota_ingreso', function (Blueprint $table) {
            $table->engine = 'InnoDB';
            $table->charset = 'utf8mb4';
            $table->collation = 'utf8mb4_unicode_ci';

            $table->id('id_ingreso');
            $table->date('fecha');
            $table->time('hora');
            $table->string('estado')->collation('utf8mb4_bin');
            $table->text('motivo');
            $table->string('nro_doc');
            $table->text('observacion')->nullable();
            $table->foreignId('id_usuario');

            $table->unique(['nro_doc'], 'uq_ni_documento');

            $table->foreign(['id_usuario'], 'fk_ni_usuario')
                ->references(['id_usuario'])->on('usuario')
                ->restrictOnDelete()->restrictOnUpdate();
        });

        foreach ([
            'ck_ni_estado' => 'CHAR_LENGTH(TRIM(`estado`)) > 0',
            'ck_ni_motivo' => 'CHAR_LENGTH(TRIM(`motivo`)) > 0',
            'ck_ni_nro_doc' => 'CHAR_LENGTH(TRIM(`nro_doc`)) > 0',
            'ck_ni_observacion' => '`observacion` IS NULL OR CHAR_LENGTH(TRIM(`observacion`)) > 0',
            'ck_ni_estado_valido' => '`estado` IN (\'BORRADOR\', \'CONFIRMADA\', \'CANCELADA\')',
        ] as $name => $condition) {
            DB::statement("ALTER TABLE `nota_ingreso` ADD CONSTRAINT `{$name}` CHECK ({$condition})");
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('nota_ingreso');
    }
};
