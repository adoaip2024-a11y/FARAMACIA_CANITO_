<?php

use App\Support\CanitoSchemaAdequacy;
use Illuminate\Database\Migrations\Migration;

return new class extends Migration
{
    public function up(): void
    {
        CanitoSchemaAdequacy::run(
            __FILE__,
            static fn () => CanitoSchemaAdequacy::createApprovedTable('existencia_presentacion'),
            static fn () => CanitoSchemaAdequacy::verifyFinalSchema(26),
        );
    }

    public function down(): void
    {
        CanitoSchemaAdequacy::refuseRollback();
    }
};
