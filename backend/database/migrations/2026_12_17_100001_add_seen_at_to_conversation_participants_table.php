<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// My space › Messages (B51): when the participant last had the conversation open on screen (the inbox reloads it
// every 30 s). A message arriving while it is open does not ring the bell.
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('conversation_participants', function (Blueprint $table) {
            $table->timestamp('seen_at')->nullable()->after('last_read_message_id');
        });
    }

    public function down(): void
    {
        Schema::table('conversation_participants', function (Blueprint $table) {
            $table->dropColumn('seen_at');
        });
    }
};
