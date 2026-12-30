<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Data saver (decisions.md 2026-12-30): the account's choice, saved on the server so it follows the person to the
// phone app. auto = on with mobile data or a slow connection (the spec's default), on, off. Shown to its owner only.
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->string('data_saver', 4)->default('auto');
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn('data_saver');
        });
    }
};
