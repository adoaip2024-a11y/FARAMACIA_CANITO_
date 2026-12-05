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
        Schema::create('empleado', function (Blueprint $table) {
            $table->engine = 'InnoDB';
            $table->charset = 'utf8mb4';
            $table->collation = 'utf8mb4_unicode_ci';

            $table->id('id_empleado');
            $table->string('nombre');
            $table->string('paterno')->nullable();
            $table->string('materno')->nullable();
            $table->decimal('sueldo', 18, 4);
            $table->string('telefono')->nullable();
            $table->date('fecha_contratacion');
            $table->string('ci');
            $table->string('direccion')->nullable();
            $table->string('estado')->collation('utf8mb4_bin');

            $table->unique(['ci'], 'uq_emp_ci');
        });

        foreach ([
            'ck_emp_nombre' => 'CHAR_LENGTH(TRIM(`nombre`)) > 0',
            'ck_emp_paterno' => '`paterno` IS NULL OR CHAR_LENGTH(TRIM(`paterno`)) > 0',
            'ck_emp_materno' => '`materno` IS NULL OR CHAR_LENGTH(TRIM(`materno`)) > 0',
            'ck_emp_sueldo' => '`sueldo` >= 0',
            'ck_emp_telefono' => '`telefono` IS NULL OR CHAR_LENGTH(TRIM(`telefono`)) > 0',
            'ck_emp_ci' => 'CHAR_LENGTH(TRIM(`ci`)) > 0',
            'ck_emp_direccion' => '`direccion` IS NULL OR CHAR_LENGTH(TRIM(`direccion`)) > 0',
            'ck_emp_estado' => 'CHAR_LENGTH(TRIM(`estado`)) > 0',
            'ck_emp_estado_valido' => '`estado` IN (\'ACTIVO\', \'INACTIVO\')',
            'ck_emp_apellidos' => '`paterno` IS NOT NULL OR `materno` IS NOT NULL',
        ] as $name => $condition) {
            DB::statement("ALTER TABLE `empleado` ADD CONSTRAINT `{$name}` CHECK ({$condition})");
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('empleado');
    }
};
