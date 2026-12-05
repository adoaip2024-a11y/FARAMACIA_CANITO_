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
        Schema::create('estante', function (Blueprint $table) {
            $table->engine = 'InnoDB';
            $table->charset = 'utf8mb4';
            $table->collation = 'utf8mb4_unicode_ci';

            $table->id('id_estante');
            $table->string('codigo');
            $table->text('descripcion')->nullable();
            $table->string('ubicacion');

            $table->unique(['codigo'], 'uq_est_codigo');
        });

        foreach ([
            'ck_est_codigo' => 'CHAR_LENGTH(TRIM(`codigo`)) > 0',
            'ck_est_descripcion' => '`descripcion` IS NULL OR CHAR_LENGTH(TRIM(`descripcion`)) > 0',
            'ck_est_ubicacion' => 'CHAR_LENGTH(TRIM(`ubicacion`)) > 0',
        ] as $name => $condition) {
            DB::statement("ALTER TABLE `estante` ADD CONSTRAINT `{$name}` CHECK ({$condition})");
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('estante');
    }
};
