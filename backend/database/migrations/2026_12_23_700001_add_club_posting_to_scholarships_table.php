<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// My space › Scholarships for clubs and academies (decisions.md 2026-12-23): a verified club or academy posts its own
// scholarships with a short "About" text, how players apply, and its declaration that it asks players for no money;
// it closes and reopens them (closed_at, rows are never deleted). Plain nullable columns only (no foreign key), so
// SQLite adds them in place and the tracker lines that point to scholarships are not touched. Who posted, edited,
// closed or reopened a scholarship is in audit_log (scholarship.posted / edited / closed / reopened).
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('scholarships', function (Blueprint $table) {
            $table->string('description', 500)->nullable()->after('age_max');
            $table->string('how_to_apply', 300)->nullable()->after('description');
            $table->boolean('free_declared')->default(false)->after('how_to_apply');
            $table->timestamp('closed_at')->nullable()->after('free_declared');
        });
    }

    public function down(): void
    {
        Schema::table('scholarships', function (Blueprint $table) {
            $table->dropColumn(['description', 'how_to_apply', 'free_declared', 'closed_at']);
        });
    }
};
