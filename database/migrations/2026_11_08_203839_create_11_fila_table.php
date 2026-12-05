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
        Schema::create('fila', function (Blueprint $table) {
            $table->engine = 'InnoDB';
            $table->charset = 'utf8mb4';
            $table->collation = 'utf8mb4_unicode_ci';

            $table->id('id_fila');
            $table->string('codigo');
            $table->text('descripcion')->nullable();
            $table->foreignId('id_estante');

            $table->unique(['id_estante', 'codigo'], 'uq_fila_codigo');

            $table->foreign(['id_estante'], 'fk_fila_estante')
                ->references(['id_estante'])->on('estante')
                ->restrictOnDelete()->restrictOnUpdate();
        });

        foreach ([
            'ck_fila_codigo' => 'CHAR_LENGTH(TRIM(`codigo`)) > 0',
            'ck_fila_descripcion' => '`descripcion` IS NULL OR CHAR_LENGTH(TRIM(`descripcion`)) > 0',
        ] as $name => $condition) {
            DB::statement("ALTER TABLE `fila` ADD CONSTRAINT `{$name}` CHECK ({$condition})");
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('fila');
    }
};
