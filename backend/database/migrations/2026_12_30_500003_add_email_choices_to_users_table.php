<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Bell emails (decisions.md 2026-12-30): the account's choices on Settings › Emails (both on by default; both off =
// no emails), and when the person last got an email about a conversation (at most one per conversation in 3 hours).
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->boolean('email_updates')->default(true);
            $table->boolean('email_messages')->default(true);
        });
        Schema::table('conversation_participants', function (Blueprint $table) {
            $table->timestamp('emailed_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('conversation_participants', function (Blueprint $table) {
            $table->dropColumn('emailed_at');
        });
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn(['email_updates', 'email_messages']);
        });
    }
};
