<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     * cod_barra es un atributo derivado de la unidad base; no se duplica en SQL.
     */
    public function up(): void
    {
        Schema::create('producto', function (Blueprint $table) {
            $table->engine = 'InnoDB';
            $table->charset = 'utf8mb4';
            $table->collation = 'utf8mb4_unicode_ci';

            $table->id('id_producto');
            $table->string('nombre');
            $table->string('concentracion');
            $table->string('contenido');
            $table->text('descripcion')->nullable();
            $table->string('estado')->collation('utf8mb4_bin');
            $table->unsignedBigInteger('stock_minimo');
            $table->boolean('requiere_vencimiento');
            $table->foreignId('id_categoria');
            $table->foreignId('id_forma_farmaceutica');
            $table->foreignId('id_medida');

            $table->foreign(['id_categoria'], 'fk_prod_categoria')
                ->references(['id_categoria'])->on('categoria')
                ->restrictOnDelete()->restrictOnUpdate();

            $table->foreign(['id_forma_farmaceutica'], 'fk_prod_forma_farmaceutica')
                ->references(['id_forma_farmaceutica'])->on('forma_farmaceutica')
                ->restrictOnDelete()->restrictOnUpdate();

            $table->foreign(['id_medida'], 'fk_prod_umedida')
                ->references(['id_medida'])->on('umedida')
                ->restrictOnDelete()->restrictOnUpdate();
        });

        foreach ([
            'ck_prod_nombre' => 'CHAR_LENGTH(TRIM(`nombre`)) > 0',
            'ck_prod_concentracion' => 'CHAR_LENGTH(TRIM(`concentracion`)) > 0',
            'ck_prod_contenido' => 'CHAR_LENGTH(TRIM(`contenido`)) > 0',
            'ck_prod_descripcion' => '`descripcion` IS NULL OR CHAR_LENGTH(TRIM(`descripcion`)) > 0',
            'ck_prod_estado' => 'CHAR_LENGTH(TRIM(`estado`)) > 0',
            'ck_prod_requiere_vencimiento' => '`requiere_vencimiento` IN (0, 1)',
            'ck_prod_estado_valido' => '`estado` IN (\'ACTIVO\', \'INACTIVO\')',
            'ck_prod_stock_minimo' => '`stock_minimo` >= 0',
        ] as $name => $condition) {
            DB::statement("ALTER TABLE `producto` ADD CONSTRAINT `{$name}` CHECK ({$condition})");
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('producto');
    }
};
