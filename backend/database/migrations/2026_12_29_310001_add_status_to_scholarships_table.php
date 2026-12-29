<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Scholarships: the Report button and moderation on Administration › Reports (decisions.md 2026-12-29). status:
// published (default: every existing row stays listed as before) | hidden (pending review: an "asks for money" report,
// or the team) | removed (by the Contactfoot team). The club's own close stays in closed_at. A plain column with a
// default, so SQLite adds it in place and the tracker lines that point to scholarships are not touched. Changes only
// through the Scholarship model methods (audit_log scholarship.hidden / removed / put_back / restored).
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('scholarships', function (Blueprint $table) {
            $table->string('status', 20)->default('published')->after('free_declared');
        });
    }

    public function down(): void
    {
        Schema::table('scholarships', function (Blueprint $table) {
            $table->dropColumn('status');
        });
    }
};
