<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Messages: guardians reply in their child's conversations (decisions.md 2026-12-30 "Messages: guardians reply"). A
// message written by a parent or guardian (as themselves, for the child) keeps that mark for every reader, also after
// the link ends or the guardian erases the account ("Deleted user").
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('messages', function (Blueprint $table) {
            $table->boolean('by_guardian')->default(false);
        });
    }

    public function down(): void
    {
        Schema::table('messages', function (Blueprint $table) {
            $table->dropColumn('by_guardian');
        });
    }
};
