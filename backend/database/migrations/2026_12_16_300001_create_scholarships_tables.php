<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// My space › Scholarships (myspace_scholarship.png): open sports scholarships (US/Canada universities) and each
// player's own tracker of scholarship applications. Codes: packages/shared/src/codes/scholarship_*.json.
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('scholarships', function (Blueprint $table) {
            $table->id();
            // Posted by a club/academy (shown only while it is verified); null = listed by Contactfoot.
            $table->foreignId('club_id')->nullable()->constrained()->cascadeOnDelete();
            $table->string('institution', 120);
            $table->char('country', 2);
            $table->string('level', 20);    // scholarship_levels: ncaa_d1, ncaa_d2, naia, njcaa, u_sports
            $table->string('funding', 20);  // scholarship_funding: full | partial
            $table->date('deadline');
            $table->unsignedTinyInteger('age_min')->nullable();
            $table->unsignedTinyInteger('age_max')->nullable();
            $table->boolean('is_demo')->default(false); // demo rows from the prototype (page says so)
            $table->timestamps();
            $table->index('deadline');
        });

        // A player's private tracker ("My applications"): a listed scholarship (scholarship_id) or one the
        // player typed in (institution, level, deadline). Nothing is sent to anyone.
        Schema::create('scholarship_applications', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('scholarship_id')->nullable()->constrained()->nullOnDelete(); // kept (with its copied texts) if the listing goes
            $table->string('institution', 120)->nullable();
            $table->string('level', 40)->nullable();
            $table->date('deadline')->nullable();
            $table->string('status', 20)->default('to_prepare'); // scholarship_statuses
            $table->timestamps();
            $table->unique(['user_id', 'scholarship_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('scholarship_applications');
        Schema::dropIfExists('scholarships');
    }
};
