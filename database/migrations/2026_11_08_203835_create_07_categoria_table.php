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
        Schema::create('categoria', function (Blueprint $table) {
            $table->engine = 'InnoDB';
            $table->charset = 'utf8mb4';
            $table->collation = 'utf8mb4_unicode_ci';

            $table->id('id_categoria');
            $table->string('nombre');
            $table->text('descripcion')->nullable();
            $table->string('estado')->collation('utf8mb4_bin');
        });

        foreach ([
            'ck_cat_nombre' => 'CHAR_LENGTH(TRIM(`nombre`)) > 0',
            'ck_cat_descripcion' => '`descripcion` IS NULL OR CHAR_LENGTH(TRIM(`descripcion`)) > 0',
            'ck_cat_estado' => 'CHAR_LENGTH(TRIM(`estado`)) > 0',
            'ck_cat_estado_valido' => '`estado` IN (\'ACTIVO\', \'INACTIVO\')',
        ] as $name => $condition) {
            DB::statement("ALTER TABLE `categoria` ADD CONSTRAINT `{$name}` CHECK ({$condition})");
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('categoria');
    }
};
