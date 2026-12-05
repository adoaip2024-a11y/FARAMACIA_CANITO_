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
        Schema::create('posicion', function (Blueprint $table) {
            $table->engine = 'InnoDB';
            $table->charset = 'utf8mb4';
            $table->collation = 'utf8mb4_unicode_ci';

            $table->id('id_posicion');
            $table->string('codigo');
            $table->text('descripcion')->nullable();
            $table->foreignId('id_fila');

            $table->unique(['id_fila', 'codigo'], 'uq_pos_codigo');

            $table->foreign(['id_fila'], 'fk_pos_fila')
                ->references(['id_fila'])->on('fila')
                ->restrictOnDelete()->restrictOnUpdate();
        });

        foreach ([
            'ck_pos_codigo' => 'CHAR_LENGTH(TRIM(`codigo`)) > 0',
            'ck_pos_descripcion' => '`descripcion` IS NULL OR CHAR_LENGTH(TRIM(`descripcion`)) > 0',
        ] as $name => $condition) {
            DB::statement("ALTER TABLE `posicion` ADD CONSTRAINT `{$name}` CHECK ({$condition})");
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('posicion');
    }
};
