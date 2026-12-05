<?php

use App\Support\CanitoSchemaAdequacy;
use Illuminate\Database\Migrations\Migration;

return new class extends Migration
{
    public function up(): void
    {
        CanitoSchemaAdequacy::run(
            __FILE__,
            static fn () => CanitoSchemaAdequacy::addApprovedUniqueIndexes(),
            static fn () => CanitoSchemaAdequacy::verifyUniqueIndexes(),
        );
    }

    public function down(): void
    {
        CanitoSchemaAdequacy::refuseRollback();
    }
};
