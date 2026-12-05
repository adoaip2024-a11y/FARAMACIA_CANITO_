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
        Schema::create('usuario', function (Blueprint $table) {
            $table->engine = 'InnoDB';
            $table->charset = 'utf8mb4';
            $table->collation = 'utf8mb4_unicode_ci';

            $table->id('id_usuario');
            $table->string('login');
            $table->string('password');
            $table->string('estado')->collation('utf8mb4_bin');
            $table->dateTime('fecha_creacion');
            $table->foreignId('id_empleado');
            $table->foreignId('id_rol');

            $table->unique(['login'], 'uq_usr_login');
            $table->unique(['id_empleado'], 'uq_usr_empleado');

            $table->foreign(['id_empleado'], 'fk_usr_empleado')
                ->references(['id_empleado'])->on('empleado')
                ->restrictOnDelete()->restrictOnUpdate();

            $table->foreign(['id_rol'], 'fk_usr_rol')
                ->references(['id_rol'])->on('rol')
                ->restrictOnDelete()->restrictOnUpdate();
        });

        foreach ([
            'ck_usr_login' => 'CHAR_LENGTH(TRIM(`login`)) > 0',
            'ck_usr_password' => 'CHAR_LENGTH(TRIM(`password`)) > 0',
            'ck_usr_estado' => 'CHAR_LENGTH(TRIM(`estado`)) > 0',
            'ck_usr_estado_valido' => '`estado` IN (\'ACTIVO\', \'INACTIVO\')',
        ] as $name => $condition) {
            DB::statement("ALTER TABLE `usuario` ADD CONSTRAINT `{$name}` CHECK ({$condition})");
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('usuario');
    }
};
