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
        Schema::create('forma_farmaceutica', function (Blueprint $table) {
            $table->engine = 'InnoDB';
            $table->charset = 'utf8mb4';
            $table->collation = 'utf8mb4_unicode_ci';

            $table->id('id_forma_farmaceutica');
            $table->string('nombre');
            $table->text('descripcion')->nullable();
        });

        foreach ([
            'ck_ff_nombre' => 'CHAR_LENGTH(TRIM(`nombre`)) > 0',
            'ck_ff_descripcion' => '`descripcion` IS NULL OR CHAR_LENGTH(TRIM(`descripcion`)) > 0',
        ] as $name => $condition) {
            DB::statement("ALTER TABLE `forma_farmaceutica` ADD CONSTRAINT `{$name}` CHECK ({$condition})");
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('forma_farmaceutica');
    }
};
