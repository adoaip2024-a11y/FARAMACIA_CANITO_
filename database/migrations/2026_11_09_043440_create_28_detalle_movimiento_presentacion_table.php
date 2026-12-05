<?php

use App\Support\CanitoSchemaAdequacy;
use Illuminate\Database\Migrations\Migration;

return new class extends Migration
{
    public function up(): void
    {
        CanitoSchemaAdequacy::run(
            __FILE__,
            static fn () => CanitoSchemaAdequacy::createApprovedTable('detalle_movimiento_presentacion'),
            static fn () => CanitoSchemaAdequacy::verifyFinalSchema(28),
        );
    }

    public function down(): void
    {
        CanitoSchemaAdequacy::refuseRollback();
    }
};
