<?php

use App\Support\CanitoSchemaAdequacy;
use Illuminate\Database\Migrations\Migration;

return new class extends Migration
{
    public function up(): void
    {
        CanitoSchemaAdequacy::run(
            __FILE__,
            static fn () => CanitoSchemaAdequacy::addApprovedForeignKeys(),
            static fn () => CanitoSchemaAdequacy::verifyForeignKeys(),
        );
    }

    public function down(): void
    {
        CanitoSchemaAdequacy::refuseRollback();
    }
};
