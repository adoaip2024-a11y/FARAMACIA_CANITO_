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
        Schema::create('cliente', function (Blueprint $table) {
            $table->engine = 'InnoDB';
            $table->charset = 'utf8mb4';
            $table->collation = 'utf8mb4_unicode_ci';

            $table->id('id_cliente');
            $table->string('nombre');
            $table->string('apellido')->nullable();
            $table->string('ci')->nullable();
            $table->string('telefono')->nullable();
            $table->string('direccion')->nullable();

            $table->unique(['ci'], 'uq_cli_ci');
        });

        foreach ([
            'ck_cli_nombre' => 'CHAR_LENGTH(TRIM(`nombre`)) > 0',
            'ck_cli_apellido' => '`apellido` IS NULL OR CHAR_LENGTH(TRIM(`apellido`)) > 0',
            'ck_cli_ci' => '`ci` IS NULL OR CHAR_LENGTH(TRIM(`ci`)) > 0',
            'ck_cli_telefono' => '`telefono` IS NULL OR CHAR_LENGTH(TRIM(`telefono`)) > 0',
            'ck_cli_direccion' => '`direccion` IS NULL OR CHAR_LENGTH(TRIM(`direccion`)) > 0',
        ] as $name => $condition) {
            DB::statement("ALTER TABLE `cliente` ADD CONSTRAINT `{$name}` CHECK ({$condition})");
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('cliente');
    }
};
