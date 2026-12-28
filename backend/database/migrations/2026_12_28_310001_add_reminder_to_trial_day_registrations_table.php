<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Trial days part 2 (decisions.md 2026-12-28): the reminder bell the day before the event (trial-days:remind, run by
// cron schedule:run). reminder_sent_for = the event date the player (and guardian) was reminded of, so a reminder goes
// once per registration and date, however often the command runs; a new date set by the club gets its own reminder.
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('trial_day_registrations', function (Blueprint $table) {
            $table->date('reminder_sent_for')->nullable()->after('withdrawn_at');
        });
    }

    public function down(): void
    {
        Schema::table('trial_day_registrations', function (Blueprint $table) {
            $table->dropColumn('reminder_sent_for');
        });
    }
};
