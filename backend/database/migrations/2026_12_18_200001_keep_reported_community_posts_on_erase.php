<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

// B79 (Claude's safety default, 2026-12-18): when an account is erased, its Community posts that were reported or
// flagged stay for the moderators with no author ("Deleted user"); the others are deleted by User::deleting. So
// community_posts.user_id becomes nullable and is set to null when the account goes (was cascadeOnDelete).
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('community_posts', function (Blueprint $table) {
            $table->dropForeign(['user_id']);
        });
        Schema::table('community_posts', function (Blueprint $table) {
            $table->unsignedBigInteger('user_id')->nullable()->change();
            $table->foreign('user_id')->references('id')->on('users')->nullOnDelete();
        });
    }

    public function down(): void
    {
        // Posts kept without an author can't go back to a NOT NULL column: they are removed first.
        DB::table('community_posts')->whereNull('user_id')->delete();
        Schema::table('community_posts', function (Blueprint $table) {
            $table->dropForeign(['user_id']);
        });
        Schema::table('community_posts', function (Blueprint $table) {
            $table->unsignedBigInteger('user_id')->nullable(false)->change();
            $table->foreign('user_id')->references('id')->on('users')->cascadeOnDelete();
        });
    }
};
