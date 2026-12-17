<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Network › For clubs: every invitation from a club to the same player goes into one club–player conversation in
// Messages; message_id is the message that carried this invitation, so the thread shows its trial date on it.
// No foreign key (SQLite can't add one to an existing table); a missing message just shows no date.
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('trial_invitations', function (Blueprint $table) {
            $table->unsignedBigInteger('message_id')->nullable()->after('conversation_id');
        });
    }

    public function down(): void
    {
        Schema::table('trial_invitations', function (Blueprint $table) {
            $table->dropColumn('message_id');
        });
    }
};
