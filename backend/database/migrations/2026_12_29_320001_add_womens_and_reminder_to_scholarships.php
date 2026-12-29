<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Scholarships follow-ups (decisions.md 2026-12-29):
// - scholarships.is_womens: a club (on its own scholarships) or the Contactfoot team (on its own rows) marks a scholarship as
//   women's football; listed, marked ones appear on Football › Women's football and under the filter on /scholarships.
// - scholarship_applications.reminder_sent_for: the deadline a tracker line was reminded of by the bell
//   (scholarships:remind, cron schedule:run), so one bell goes per member, scholarship and deadline however often it runs.
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('scholarships', function (Blueprint $table) {
            $table->boolean('is_womens')->default(false)->after('free_declared');
        });
        Schema::table('scholarship_applications', function (Blueprint $table) {
            $table->date('reminder_sent_for')->nullable()->after('status');
        });
    }

    public function down(): void
    {
        Schema::table('scholarship_applications', function (Blueprint $table) {
            $table->dropColumn('reminder_sent_for');
        });
        Schema::table('scholarships', function (Blueprint $table) {
            $table->dropColumn('is_womens');
        });
    }
};
