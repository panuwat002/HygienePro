<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('random_audits', function (Blueprint $table) {
            // The clock window the audit was actually carried out in.
            // NULL means "nobody has opened the task yet", NOT "audited in the
            // drawn shift" - every row that exists before this migration is NULL.
            $table->string('actual_shift')->nullable()->after('shift');
        });
    }

    public function down(): void
    {
        Schema::table('random_audits', function (Blueprint $table) {
            $table->dropColumn('actual_shift');
        });
    }
};
