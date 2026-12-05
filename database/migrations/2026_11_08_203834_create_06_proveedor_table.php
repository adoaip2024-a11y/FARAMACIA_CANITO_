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
        Schema::create('proveedor', function (Blueprint $table) {
            $table->engine = 'InnoDB';
            $table->charset = 'utf8mb4';
            $table->collation = 'utf8mb4_unicode_ci';

            $table->id('id_proveedor');
            $table->string('nombre');
            $table->string('razon_social')->nullable();
            $table->string('nit')->nullable();
            $table->string('telefono')->nullable();
            $table->string('correo')->nullable();
            $table->string('direccion')->nullable();

            $table->unique(['nit'], 'uq_prov_nit');
        });

        foreach ([
            'ck_prov_nombre' => 'CHAR_LENGTH(TRIM(`nombre`)) > 0',
            'ck_prov_razon_social' => '`razon_social` IS NULL OR CHAR_LENGTH(TRIM(`razon_social`)) > 0',
            'ck_prov_nit' => '`nit` IS NULL OR CHAR_LENGTH(TRIM(`nit`)) > 0',
            'ck_prov_telefono' => '`telefono` IS NULL OR CHAR_LENGTH(TRIM(`telefono`)) > 0',
            'ck_prov_correo' => '`correo` IS NULL OR CHAR_LENGTH(TRIM(`correo`)) > 0',
            'ck_prov_direccion' => '`direccion` IS NULL OR CHAR_LENGTH(TRIM(`direccion`)) > 0',
        ] as $name => $condition) {
            DB::statement("ALTER TABLE `proveedor` ADD CONSTRAINT `{$name}` CHECK ({$condition})");
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('proveedor');
    }
};
