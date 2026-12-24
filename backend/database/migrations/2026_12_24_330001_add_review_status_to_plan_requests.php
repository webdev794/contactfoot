<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Administration part 3b › Requests (decisions.md 2026-12-24): the Contactfoot team marks a member's plan request, gift
// request or Photographer Pro request "contacted" or "closed" (null = waiting). No payment, the plan never changes; the
// member sees the status on Plans. The team's note stays in admin_decisions (team only). A new request (another plan, a
// Photographer Pro request ticked again) starts waiting again (model hooks).
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('plan_requests', function (Blueprint $table) {
            $table->string('review_status', 10)->nullable();      // null (waiting) | contacted | closed
            $table->timestamp('reviewed_at')->nullable();
        });
        Schema::table('plan_gifts', function (Blueprint $table) {
            $table->string('review_status', 10)->nullable();
            $table->timestamp('reviewed_at')->nullable();
        });
        Schema::table('photographer_profiles', function (Blueprint $table) {
            $table->string('pro_review_status', 10)->nullable();  // of the Photographer Pro request (pro_requested_at)
            $table->timestamp('pro_reviewed_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('photographer_profiles', function (Blueprint $table) {
            $table->dropColumn(['pro_review_status', 'pro_reviewed_at']);
        });
        Schema::table('plan_gifts', function (Blueprint $table) {
            $table->dropColumn(['review_status', 'reviewed_at']);
        });
        Schema::table('plan_requests', function (Blueprint $table) {
            $table->dropColumn(['review_status', 'reviewed_at']);
        });
    }
};
