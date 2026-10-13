<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Records who entered each line of a round.
 *
 * An area round is 86 checkpoints across a dozen rooms, and the system hands
 * the same session to whoever opens it next - one round per department, shift
 * and day, by design. More than one person therefore contributes to it, and
 * "who inspected this" was being read off the session, meaning whoever pressed
 * Start. One field answering for everybody in the round.
 *
 * Backfilled from the session's inspector, which is not a guess for existing
 * rows: until now only the person who opened a session could write into it.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('inspection_logs', function (Blueprint $table) {
            $table->foreignId('recorded_by')
                ->nullable()
                ->after('session_id')
                ->constrained('users')
                ->nullOnDelete();
        });

        DB::table('inspection_logs')
            ->whereNull('recorded_by')
            ->update([
                'recorded_by' => DB::raw(
                    '(select inspector_id from inspection_sessions where inspection_sessions.id = inspection_logs.session_id)'
                ),
            ]);
    }

    public function down(): void
    {
        Schema::table('inspection_logs', function (Blueprint $table) {
            $table->dropConstrainedForeignId('recorded_by');
        });
    }
};
