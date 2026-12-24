<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Administration part 2a (decisions.md 2026-12-24): decisions on the Reports tab (an offer, a trial day, a Community post,
// a conversation, a guardian link or a single report) and on the Guardian links tab are about something else than a club
// or a member: subject_type / subject_id say what (the page shows the latest decision of each item, with Undo). club_id /
// user_id stay set only when the reason was shown to that club's staff or member (their bell), so a note meant for the
// team never reaches a member's "Copy my data".
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('admin_decisions', function (Blueprint $table) {
            $table->nullableMorphs('subject');
        });
    }

    public function down(): void
    {
        Schema::table('admin_decisions', function (Blueprint $table) {
            $table->dropMorphs('subject');
        });
    }
};
