<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Network › Community: posts (plain text, one category) and likes (one per member and post). Club staff post as their
// verified club (club_id). status changes only through App\Models\CommunityPost's methods (published | hidden pending
// review | removed by a moderator | deleted by its author), never by query-builder updates. flags: the rule-based
// warning signs found when it was posted (moderation flag, not AI); flagged_at set when they need a moderator's look.
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('community_posts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('club_id')->nullable()->constrained()->cascadeOnDelete(); // posted as the club
            $table->string('category', 20);                          // community_categories code
            $table->text('body');                                    // plain text, shown as text (never HTML)
            $table->string('status', 20)->default('published');      // community_post_statuses code
            $table->json('flags')->nullable();                       // warning signs found when posted
            $table->timestamp('flagged_at')->nullable();             // needs a moderator's look
            $table->string('hidden_reason', 60)->nullable();
            $table->timestamp('reviewed_at')->nullable();            // a moderator decided (kept, hidden or removed)
            $table->foreignId('reviewed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->index(['status', 'created_at']);
        });

        Schema::create('community_post_likes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('community_post_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->timestamp('created_at')->nullable();
            $table->unique(['community_post_id', 'user_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('community_post_likes');
        Schema::dropIfExists('community_posts');
    }
};
