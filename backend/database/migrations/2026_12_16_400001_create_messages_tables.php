<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// My space › Messages (myspace_messages.png): the protected inbox. A conversation has participants (the two
// sides, plus read-only guardians of an under-18 side) and messages. Rules: App\Models\Conversation.
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('conversations', function (Blueprint $table) {
            $table->id();
            // Club side: every member of this club takes part and the other side sees the club's name.
            $table->foreignId('club_id')->nullable()->constrained()->nullOnDelete();
            // What it is about: an application or a virtual trial submission (null = direct contact).
            $table->nullableMorphs('context');
            $table->foreignId('started_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('last_message_at')->nullable()->index();
            $table->timestamps();
        });

        Schema::create('conversation_participants', function (Blueprint $table) {
            $table->id();
            $table->foreignId('conversation_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            // person: one side (player, coach, agent...) · club: staff of conversations.club_id · guardian: read-only copy.
            $table->string('role', 10)->default('person');
            // Messages up to this id are read (ids, not times: two messages can share a second).
            $table->unsignedBigInteger('last_read_message_id')->nullable();
            // Set when this participant blocked the conversation: nobody can write until they unblock.
            $table->timestamp('blocked_at')->nullable();
            $table->timestamps();
            $table->unique(['conversation_id', 'user_id']);
            $table->index('user_id');
        });

        Schema::create('messages', function (Blueprint $table) {
            $table->id();
            $table->foreignId('conversation_id')->constrained()->cascadeOnDelete();
            // null once the author erased their account: the other side keeps the text as "Deleted user".
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->text('body');
            $table->timestamps();
            $table->index(['conversation_id', 'id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('messages');
        Schema::dropIfExists('conversation_participants');
        Schema::dropIfExists('conversations');
    }
};
